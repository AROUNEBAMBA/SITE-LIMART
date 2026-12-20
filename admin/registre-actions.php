<?php
/*
 * LIMART : actions du registre (formulaires envoyés depuis l'espace artiste).
 * Inclus par admin/index.php APRÈS la vérification de connexion et du jeton de sécurité.
 */
declare(strict_types=1);
if (!defined('LIMART_ADMIN')) { http_response_code(404); exit; }

$rid = (int)($_POST['registre_id'] ?? 0);
$versFiche = fn(int $i) => './?page=registre_fiche&id=' . $i;

/** Date AAAA-MM-JJ valide, ou '' si vide ; lève une erreur si mal formée. */
$lireDate = function (string $champ, string $nom): string {
    $v = trim((string)($_POST[$champ] ?? ''));
    if ($v === '') return '';
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v) throw new RuntimeException("La $nom n'est pas une date valide.");
    return $v;
};

if ($action === 'registre_enregistrer') {
    $avant = $rid ? registre_fiche($db, $rid) : null;
    if ($rid && !$avant) aller('./?page=registre', 'Fiche introuvable.', true);
    $verrouille = $avant && $avant['matricule'] !== null;
    $v = [
        'titre' => champ('titre', 160),
        'description' => mb_substr(str_replace("\r\n", "\n", (string)($_POST['description'] ?? '')), 0, 8000),
        'technique' => champ('technique', 120),
        'materiaux' => champ('materiaux', 255),
        'dimensions' => champ('dimensions', 80),
        'informations' => mb_substr(str_replace("\r\n", "\n", (string)($_POST['informations'] ?? '')), 0, 8000),
    ];
    try {
        if ($v['titre'] === '') throw new RuntimeException('Le titre est obligatoire.');
        if ($verrouille) {
            // Ce qui compose le matricule est figé après validation.
            foreach (['date_debut', 'date_finition', 'duree_mois', 'duree_justification'] as $c) {
                if (isset($_POST[$c]) && (string)$_POST[$c] !== (string)($avant[$c] ?? '')) {
                    throw new RuntimeException('Les dates et la durée sont verrouillées : elles composent le matricule ' . $avant['matricule'] . '.');
                }
            }
            if (isset($_POST['matricule']) && $_POST['matricule'] !== $avant['matricule']) throw new RuntimeException('Le matricule ne peut jamais être modifié.');
        } else {
            $debut = $lireDate('date_debut', 'date de début');
            $fin = $lireDate('date_finition', 'date de finition');
            if ($fin !== '' && $fin > date('Y-m-d')) throw new RuntimeException('La date de finition ne peut pas être dans le futur.');
            if ($debut !== '' && $fin !== '' && $debut > $fin) throw new RuntimeException('La date de début doit précéder la date de finition.');
            $calculee = ($debut !== '' && $fin !== '') ? registre_duree_calculee($debut, $fin) : null;
            $saisie = trim((string)($_POST['duree_mois'] ?? ''));
            $justif = champ('duree_justification', 255);
            if ($saisie !== '' && (!ctype_digit($saisie) || (int)$saisie < 1 || (int)$saisie > REGISTRE_DUREE_MAX)) throw new RuntimeException('La durée de réalisation doit être un nombre de mois entre 1 et 99.');
            $duree = $saisie !== '' ? (int)$saisie : $calculee;
            if ($duree !== null && $duree !== $calculee && mb_strlen($justif) < 10) {
                throw new RuntimeException($calculee === null
                    ? 'Sans date de début, la durée saisie à la main doit être justifiée (10 caractères au moins).'
                    : "La durée calculée est de $calculee mois : pour retenir $duree mois, indiquez la justification (10 caractères au moins).");
            }
            if ($duree === $calculee) $justif = '';
            $v += ['date_debut' => $debut ?: null, 'date_finition' => $fin ?: null, 'duree_calculee' => $calculee, 'duree_mois' => $duree, 'duree_justification' => $justif];
        }
        $photo = null;
        if (($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $photo = enregistrer_photo($_FILES['photo'], 'fiche', DOSSIER_REGISTRE)[0];
        }
        if (!$avant && !$photo) throw new RuntimeException('La photographie principale est obligatoire.');
        $signature = null;
        if (($_FILES['signature']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $signature = registre_enregistrer_signature($_FILES['signature']);
        }
    } catch (RuntimeException $e) {
        $erreurForm = $e->getMessage();
        $page = 'registre_fiche';
        $_GET['id'] = (string)$rid;
        $valeursRegistre = array_merge($avant ?? [], $v, array_intersect_key($_POST, array_flip(['date_debut', 'date_finition', 'duree_mois', 'duree_justification'])));
        return;
    }

    $maintenant = date('Y-m-d H:i:s');
    if ($photo) $v['photo'] = $photo;
    if ($signature) $v['signature'] = $signature;
    $db->beginTransaction();
    try {
        if ($avant) {
            $changements = [];
            foreach ($v as $c => $val) {
                $ancien = $avant[$c];
                if ((string)$ancien !== (string)$val) {
                    $court = fn($x) => is_string($x) && mb_strlen($x) > 160 ? mb_substr($x, 0, 157) . '…' : $x;
                    $changements[$c] = in_array($c, ['photo', 'signature'], true) ? 'nouveau fichier' : [$court($ancien), $court($val)];
                }
            }
            if ($changements) {
                $sets = implode(', ', array_map(fn($c) => "$c = ?", array_keys($v)));
                $db->prepare("UPDATE registre_oeuvres SET $sets, modifie_le = ? WHERE id = ?")->execute([...array_values($v), $maintenant, $rid]);
                registre_historique($db, $rid, 'modification', $changements);
            }
            $id = $rid;
        } else {
            $cols = array_keys($v);
            $db->prepare('INSERT INTO registre_oeuvres (' . implode(', ', $cols) . ', cree_le, modifie_le) VALUES (' . implode(', ', array_fill(0, count($cols) + 2, '?')) . ')')
                ->execute([...array_values($v), $maintenant, $maintenant]);
            $id = (int)$db->lastInsertId();
            registre_historique($db, $id, 'creation', ['origine' => 'registre', 'titre' => $v['titre']]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($photo) supprimer_photo($photo);
        throw $e;
    }
    if ($avant && $photo && $avant['photo'] !== '') supprimer_photo($avant['photo']);
    $certif = $avant && $avant['matricule'] !== null ? registre_certificat_actuel($db, $rid) : null;
    aller($versFiche($id), $avant
        ? 'Fiche enregistrée.' . ($certif && $certif['statut'] === 'valide' && !empty($changements) ? ' Les informations ont changé depuis le certificat en vigueur : pensez à le rééditer.' : '')
        : 'Fiche créée au registre (brouillon). Vérifiez-la puis validez-la pour attribuer le matricule.');
}

if ($action === 'registre_valider' && $rid) {
    try {
        $m = registre_attribuer_matricule($db, $rid);
        journal_admin('Œuvre immatriculée', $m);
        aller($versFiche($rid), "Œuvre validée. Matricule officiel attribué : $m. Il ne pourra plus jamais être modifié.");
    } catch (RuntimeException $e) {
        aller($versFiche($rid), $e->getMessage(), true);
    }
}

if ($action === 'registre_supprimer_brouillon' && $rid) {
    $f = registre_fiche($db, $rid);
    if (!$f || $f['matricule'] !== null) aller($versFiche($rid), 'Une œuvre immatriculée ne peut jamais être supprimée du registre.', true);
    $medias = $db->prepare('SELECT fichier FROM registre_medias WHERE registre_id = ?');
    $medias->execute([$rid]);
    $fichiers = $medias->fetchAll(PDO::FETCH_COLUMN);
    $db->beginTransaction();
    $db->prepare('DELETE FROM registre_medias WHERE registre_id = ?')->execute([$rid]);
    $db->prepare('DELETE FROM registre_oeuvres WHERE id = ? AND matricule IS NULL')->execute([$rid]);
    registre_historique($db, $rid, 'brouillon_supprime', ['titre' => $f['titre']]);
    $db->commit();
    foreach ([$f['photo'], ...$fichiers] as $x) if ($x) supprimer_photo($x);
    aller('./?page=registre', 'Le brouillon « ' . $f['titre'] . ' » a été supprimé.');
}

if ($action === 'registre_media_ajouter' && $rid) {
    if (!registre_fiche($db, $rid)) aller('./?page=registre', 'Fiche introuvable.', true);
    $type = ($_POST['type'] ?? '') === 'video' ? 'video' : 'photo';
    try {
        if (($_FILES['media']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) throw new RuntimeException('Choisissez un fichier.');
        $fichier = $type === 'photo' ? enregistrer_photo($_FILES['media'], 'media', DOSSIER_REGISTRE)[0] : enregistrer_video($_FILES['media'], DOSSIER_REGISTRE, 'video');
    } catch (RuntimeException $e) {
        aller($versFiche($rid) . '#medias', $e->getMessage(), true);
    }
    $legende = champ('legende', 160);
    $db->beginTransaction();
    $db->prepare('INSERT INTO registre_medias (registre_id, type, fichier, legende, cree_le) VALUES (?, ?, ?, ?, ?)')->execute([$rid, $type, $fichier, $legende, date('Y-m-d H:i:s')]);
    registre_historique($db, $rid, 'media_ajoute', ['type' => $type, 'legende' => $legende]);
    $db->commit();
    aller($versFiche($rid) . '#medias', $type === 'photo' ? 'Photographie ajoutée.' : 'Vidéo ajoutée.');
}

if ($action === 'registre_media_supprimer' && $rid) {
    $q = $db->prepare('SELECT * FROM registre_medias WHERE id = ? AND registre_id = ?');
    $q->execute([(int)($_POST['media_id'] ?? 0), $rid]);
    if ($m = $q->fetch()) {
        $db->beginTransaction();
        $db->prepare('DELETE FROM registre_medias WHERE id = ?')->execute([$m['id']]);
        registre_historique($db, $rid, 'media_supprime', ['type' => $m['type'], 'legende' => $m['legende']]);
        $db->commit();
        supprimer_photo($m['fichier']);
    }
    aller($versFiche($rid) . '#medias', 'Fichier retiré de la fiche.');
}

if ($action === 'registre_signature_generale') {
    try {
        $s = registre_enregistrer_signature($_FILES['signature'] ?? []);
    } catch (RuntimeException $e) {
        aller('./?page=registre#signature', $e->getMessage(), true);
    }
    registre_definir_reglage($db, 'signature', $s);
    registre_historique($db, null, 'signature_artiste', ['fichier' => basename($s)]);
    aller('./?page=registre#signature', 'Signature de l\'artiste enregistrée. Elle figurera sur les certificats.');
}

if ($action === 'registre_certificat' && $rid) {
    try {
        $c = certificat_emettre($db, $rid, champ('motif', 255));
        journal_admin($c['version'] === 1 ? 'Certificat émis' : 'Certificat réédité', (string)(registre_fiche($db, $rid)['matricule'] ?? ''));
        aller($versFiche($rid) . '#certificat', $c['version'] === 1 ? 'Certificat d\'authenticité émis.' : 'Certificat réédité (version ' . $c['version'] . '). L\'ancienne version est marquée « remplacée ».');
    } catch (RuntimeException $e) {
        aller($versFiche($rid) . '#certificat', $e->getMessage(), true);
    }
}

if ($action === 'registre_certificat_revoquer' && $rid) {
    try {
        certificat_revoquer($db, (int)($_POST['certificat_id'] ?? 0), champ('motif', 255));
        aller($versFiche($rid) . '#certificat', 'Certificat révoqué. La page de vérification l\'indique désormais.');
    } catch (RuntimeException $e) {
        aller($versFiche($rid) . '#certificat', $e->getMessage(), true);
    }
}

if ($action === 'registre_statut' && $rid) {
    $f = registre_fiche($db, $rid);
    $nouveau = (string)($_POST['statut'] ?? '');
    $motif = champ('motif', 255);
    if (!$f || $f['matricule'] === null) aller($versFiche($rid), 'Le statut se gère après la validation de l\'œuvre.', true);
    if (!in_array($nouveau, ['enregistree', 'signalee', 'revoquee'], true) || $nouveau === $f['statut']) aller($versFiche($rid) . '#statut', 'Choisissez un nouveau statut.', true);
    if (mb_strlen($motif) < 5) aller($versFiche($rid) . '#statut', 'Indiquez le motif du changement de statut.', true);
    $db->beginTransaction();
    $db->prepare('UPDATE registre_oeuvres SET statut = ?, statut_motif = ?, modifie_le = ? WHERE id = ?')->execute([$nouveau, $nouveau === 'enregistree' ? '' : $motif, date('Y-m-d H:i:s'), $rid]);
    registre_historique($db, $rid, 'statut', ['avant' => $f['statut'], 'apres' => $nouveau, 'motif' => $motif]);
    $db->commit();
    aller($versFiche($rid) . '#statut', 'Statut mis à jour : ' . REGISTRE_STATUTS[$nouveau] . '.');
}

if ($action === 'registre_provenance' && $rid) {
    $f = registre_fiche($db, $rid);
    $type = (string)($_POST['type'] ?? '');
    $acquereur = champ('acquereur', 160);
    try {
        if (!$f || $f['matricule'] === null) throw new RuntimeException('La provenance se documente après la validation de l\'œuvre.');
        if (!isset(PROVENANCE_TYPES[$type])) throw new RuntimeException('Choisissez le type de transfert.');
        if ($acquereur === '') throw new RuntimeException('Indiquez le nom du nouveau propriétaire.');
        $date = $lireDate('date_evenement', 'date du transfert');
    } catch (RuntimeException $e) {
        aller($versFiche($rid) . '#provenance', $e->getMessage(), true);
    }
    $db->beginTransaction();
    $db->prepare('INSERT INTO registre_provenance (registre_id, type, date_evenement, acquereur, contact, prix, note, cree_le) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$rid, $type, $date ?: null, $acquereur, champ('contact', 255), champ('prix', 60), mb_substr((string)($_POST['note'] ?? ''), 0, 4000), date('Y-m-d H:i:s')]);
    // L'historique ne contient pas de données personnelles : il renvoie à la déclaration n°.
    registre_historique($db, $rid, 'provenance_declaree', ['declaration' => (int)$db->lastInsertId(), 'type' => $type]);
    $db->commit();
    aller($versFiche($rid) . '#provenance', 'Déclaration enregistrée. Elle ne compte qu\'après votre vérification (bouton « Vérifiée »).');
}

if ($action === 'registre_provenance_traiter' && $rid) {
    $pid = (int)($_POST['provenance_id'] ?? 0);
    $decision = ($_POST['decision'] ?? '') === 'verifiee' ? 'verifiee' : 'rejetee';
    $motif = champ('motif', 255);
    if ($decision === 'rejetee' && mb_strlen($motif) < 5) aller($versFiche($rid) . '#provenance', 'Indiquez le motif du rejet.', true);
    $db->beginTransaction();
    $q = $db->prepare("UPDATE registre_provenance SET statut = ?, motif = ?, traite_le = ? WHERE id = ? AND registre_id = ? AND statut = 'declaree'");
    $q->execute([$decision, $motif, date('Y-m-d H:i:s'), $pid, $rid]);
    if ($q->rowCount() === 1) registre_historique($db, $rid, $decision === 'verifiee' ? 'provenance_verifiee' : 'provenance_rejetee', ['declaration' => $pid, 'motif' => $motif]);
    $db->commit();
    aller($versFiche($rid) . '#provenance', $decision === 'verifiee' ? 'Changement de propriétaire vérifié et inscrit au registre.' : 'Déclaration rejetée.');
}
