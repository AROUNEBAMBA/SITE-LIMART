<?php
/*
 * LIMART : registre officiel des œuvres (matricules, historique, provenance, certificats).
 *
 * Matricule : LIM-AAAA-MM-DD-NNN
 *   AAAA = année de finition, MM = mois de finition, DD = durée de réalisation en mois,
 *   NNN = numéro chronologique, indépendant pour chaque combinaison (AAAA, MM, DD).
 *
 * Règles d'intégrité :
 *   - le matricule est attribué côté serveur, dans une transaction, par un compteur atomique ;
 *   - il n'est jamais modifiable ni réattribuable (aucun chemin de code ne le change ; index UNIQUE) ;
 *   - une fiche validée n'est jamais supprimée (retirer une œuvre du catalogue public ne touche pas au registre) ;
 *   - l'historique est en ajout seul et chaîné par empreintes SHA-256 : toute ligne modifiée,
 *     insérée ou supprimée en dehors de l'application est détectée par registre_verifier_historique().
 */
declare(strict_types=1);

const DOSSIER_REGISTRE = 'img/registre';        // photos et vidéos des fiches (publiques)
const DOSSIER_PRIVE = 'prive';                   // signatures et certificats PDF (jamais servis directement)
const REGISTRE_DUREE_MAX = 99;                   // DD sur deux chiffres
const REGISTRE_NUMERO_MAX = 999;                 // NNN sur trois chiffres
const REGISTRE_STATUTS = [
    'brouillon'  => 'Brouillon',
    'enregistree' => 'Enregistrée',
    'signalee'   => 'Signalée',
    'revoquee'   => 'Révoquée',
];
const PROVENANCE_TYPES = [
    'premiere_vente' => 'Première vente',
    'vente'          => 'Revente',
    'donation'       => 'Donation',
    'succession'     => 'Succession',
    'autre'          => 'Autre transfert',
];
const MOIS_FR = [1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

function preparer_registre(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS registre_oeuvres (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        oeuvre_id INT UNSIGNED NULL UNIQUE,
        matricule VARCHAR(20) NULL UNIQUE,
        annee SMALLINT UNSIGNED NULL,
        mois TINYINT UNSIGNED NULL,
        duree TINYINT UNSIGNED NULL,
        numero SMALLINT UNSIGNED NULL,
        titre VARCHAR(160) NOT NULL,
        description TEXT NOT NULL,
        technique VARCHAR(120) NOT NULL DEFAULT '',
        materiaux VARCHAR(255) NOT NULL DEFAULT '',
        dimensions VARCHAR(80) NOT NULL DEFAULT '',
        date_debut DATE NULL,
        date_finition DATE NULL,
        duree_calculee TINYINT UNSIGNED NULL,
        duree_mois TINYINT UNSIGNED NULL,
        duree_justification VARCHAR(255) NOT NULL DEFAULT '',
        date_enregistrement DATE NULL,
        informations TEXT NOT NULL,
        photo VARCHAR(255) NOT NULL DEFAULT '',
        signature VARCHAR(255) NOT NULL DEFAULT '',
        statut VARCHAR(20) NOT NULL DEFAULT 'brouillon',
        statut_motif VARCHAR(255) NOT NULL DEFAULT '',
        cree_le DATETIME NOT NULL,
        modifie_le DATETIME NOT NULL,
        valide_le DATETIME NULL,
        INDEX idx_combinaison (annee, mois, duree),
        INDEX idx_statut (statut)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS registre_compteurs (
        annee SMALLINT UNSIGNED NOT NULL,
        mois TINYINT UNSIGNED NOT NULL,
        duree TINYINT UNSIGNED NOT NULL,
        dernier SMALLINT UNSIGNED NOT NULL,
        PRIMARY KEY (annee, mois, duree)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS registre_medias (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        registre_id INT UNSIGNED NOT NULL,
        type VARCHAR(10) NOT NULL,
        fichier VARCHAR(255) NOT NULL,
        legende VARCHAR(160) NOT NULL DEFAULT '',
        cree_le DATETIME NOT NULL,
        INDEX idx_registre (registre_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS certificats (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        registre_id INT UNSIGNED NOT NULL,
        version SMALLINT UNSIGNED NOT NULL,
        statut VARCHAR(12) NOT NULL DEFAULT 'valide',
        emis_le DATETIME NOT NULL,
        fichier VARCHAR(255) NOT NULL,
        empreinte CHAR(64) NOT NULL UNIQUE,
        empreinte_donnees CHAR(64) NOT NULL,
        motif VARCHAR(255) NOT NULL DEFAULT '',
        change_le DATETIME NULL,
        UNIQUE KEY uniq_version (registre_id, version)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS registre_provenance (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        registre_id INT UNSIGNED NOT NULL,
        type VARCHAR(20) NOT NULL,
        date_evenement DATE NULL,
        acquereur VARCHAR(160) NOT NULL,
        contact VARCHAR(255) NOT NULL DEFAULT '',
        prix VARCHAR(60) NOT NULL DEFAULT '',
        note TEXT NOT NULL,
        statut VARCHAR(12) NOT NULL DEFAULT 'declaree',
        motif VARCHAR(255) NOT NULL DEFAULT '',
        cree_le DATETIME NOT NULL,
        traite_le DATETIME NULL,
        INDEX idx_registre (registre_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS registre_historique (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        registre_id INT UNSIGNED NULL,
        quand DATETIME NOT NULL,
        type VARCHAR(40) NOT NULL,
        detail TEXT NOT NULL,
        auteur VARCHAR(160) NOT NULL,
        ip_hash CHAR(64) NOT NULL,
        empreinte_prec CHAR(64) NOT NULL,
        empreinte CHAR(64) NOT NULL,
        INDEX idx_registre (registre_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Tête de la chaîne d'empreintes : détecte aussi la suppression des dernières lignes de l'historique.
    $db->exec("CREATE TABLE IF NOT EXISTS registre_chaine (
        id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
        empreinte CHAR(64) NOT NULL,
        nombre INT UNSIGNED NOT NULL DEFAULT 0
    ) ENGINE=InnoDB");
    $db->exec("INSERT IGNORE INTO registre_chaine (id, empreinte, nombre) VALUES (1, '" . str_repeat('0', 64) . "', 0)");
    $db->exec("CREATE TABLE IF NOT EXISTS registre_reglages (
        cle VARCHAR(40) NOT NULL PRIMARY KEY,
        valeur VARCHAR(255) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS verifications_publiques (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        ip_hash CHAR(64) NOT NULL,
        quand DATETIME NOT NULL,
        INDEX idx_ip (ip_hash, quand)
    ) ENGINE=InnoDB");
}

/* ---------- Durée de réalisation ---------- */

/**
 * Durée en mois entre le début et la finition : nombre de jours ÷ durée moyenne d'un mois (30,44 jours),
 * arrondi au mois le plus proche, 1 au minimum.
 * Ex. 15/06 → 10/09 = 87 jours = 2,86 mois → 3 ; 01/03 → 20/03 = 0,6 mois → 1 ; 01/01/2025 → 01/01/2027 → 24.
 */
function registre_duree_calculee(string $debut, string $fin): ?int
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $debut);
    $f = DateTimeImmutable::createFromFormat('!Y-m-d', $fin);
    if (!$d || !$f || $d->format('Y-m-d') !== $debut || $f->format('Y-m-d') !== $fin || $f < $d) return null;
    $jours = (int)$d->diff($f)->days;
    return max(1, (int)round($jours / 30.436875, 0, PHP_ROUND_HALF_UP));
}

/** Durée lue dans un texte libre du catalogue : « 7 mois de peinture », « 2 ans », « 1 an et 6 mois ». */
function registre_duree_depuis_texte(string $texte): ?int
{
    $t = mb_strtolower($texte, 'UTF-8');
    $ans = preg_match('/(\d+)\s*ans?\b/u', $t, $a) ? (int)$a[1] : 0;
    $mois = preg_match('/(\d+)\s*mois\b/u', $t, $m) ? (int)$m[1] : 0;
    $total = $ans * 12 + $mois;
    return $total > 0 ? $total : null;
}

function registre_format_matricule(int $annee, int $mois, int $duree, int $numero): string
{
    return sprintf('LIM-%04d-%02d-%02d-%03d', $annee, $mois, $duree, $numero);
}

function registre_matricule_valide(string $m): bool
{
    return (bool)preg_match('/^LIM-(\d{4})-(0[1-9]|1[0-2])-(\d{2})-(\d{3})$/', $m, $p)
        && (int)$p[3] >= 1 && (int)$p[4] >= 1;
}

function registre_mois_annee(?int $mois, ?int $annee): string
{
    return $mois && $annee ? MOIS_FR[$mois] . ' ' . $annee : '';
}

function registre_duree_texte(?int $mois): string
{
    if (!$mois) return '';
    return $mois . ' mois';
}

function registre_auteur(): string
{
    return 'Administrateur (' . admin_email() . ')';
}

/* ---------- Historique chaîné ---------- */

function registre_empreinte_evenement(string $prec, ?int $registreId, string $quand, string $type, string $detail, string $auteur, string $ipHash): string
{
    return hash('sha256', implode("\x1f", [$prec, (string)($registreId ?? ''), $quand, $type, $detail, $auteur, $ipHash]));
}

/** Ajoute un événement à l'historique (à appeler de préférence dans la transaction de l'opération). */
function registre_historique(PDO $db, ?int $registreId, string $type, array $detail = []): void
{
    $propre = !$db->inTransaction();
    if ($propre) $db->beginTransaction();
    try {
        $tete = $db->query('SELECT empreinte, nombre FROM registre_chaine WHERE id = 1 FOR UPDATE')->fetch();
        $prec = (string)$tete['empreinte'];
        $quand = date('Y-m-d H:i:s');
        $json = json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $auteur = registre_auteur();
        $ip = ip_hash();
        $empreinte = registre_empreinte_evenement($prec, $registreId, $quand, $type, $json, $auteur, $ip);
        $db->prepare('INSERT INTO registre_historique (registre_id, quand, type, detail, auteur, ip_hash, empreinte_prec, empreinte) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$registreId, $quand, $type, $json, $auteur, $ip, $prec, $empreinte]);
        $db->prepare('UPDATE registre_chaine SET empreinte = ?, nombre = nombre + 1 WHERE id = 1')->execute([$empreinte]);
        if ($propre) $db->commit();
    } catch (Throwable $e) {
        if ($propre && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/**
 * Vérifie toute la chaîne de l'historique.
 * @return array{ok: bool, nombre: int, probleme: string}
 */
function registre_verifier_historique(PDO $db): array
{
    $prec = str_repeat('0', 64);
    $n = 0;
    $q = $db->query('SELECT * FROM registre_historique ORDER BY id');
    while ($e = $q->fetch()) {
        $n++;
        if (!hash_equals($prec, (string)$e['empreinte_prec'])) {
            return ['ok' => false, 'nombre' => $n, 'probleme' => "Rupture de la chaîne à l'événement n° {$e['id']} (événement précédent supprimé ou modifié)."];
        }
        $calc = registre_empreinte_evenement($prec, $e['registre_id'] !== null ? (int)$e['registre_id'] : null, (string)$e['quand'], (string)$e['type'], (string)$e['detail'], (string)$e['auteur'], (string)$e['ip_hash']);
        if (!hash_equals($calc, (string)$e['empreinte'])) {
            return ['ok' => false, 'nombre' => $n, 'probleme' => "L'événement n° {$e['id']} a été modifié en dehors de l'application."];
        }
        $prec = $calc;
    }
    $tete = $db->query('SELECT empreinte, nombre FROM registre_chaine WHERE id = 1')->fetch();
    if (!$tete || !hash_equals((string)$tete['empreinte'], $prec) || (int)$tete['nombre'] !== $n) {
        return ['ok' => false, 'nombre' => $n, 'probleme' => 'Les derniers événements de l\'historique ont été supprimés en dehors de l\'application.'];
    }
    return ['ok' => true, 'nombre' => $n, 'probleme' => ''];
}

/* ---------- Attribution du matricule (atomique) ---------- */

/** Champs indispensables avant de valider une fiche ; renvoie la liste des manques. */
function registre_manques(array $f): array
{
    $manques = [];
    if (trim((string)$f['titre']) === '') $manques[] = 'le titre';
    if ((string)$f['photo'] === '') $manques[] = 'la photographie principale';
    if (empty($f['date_finition'])) $manques[] = 'la date de finition';
    if (empty($f['duree_mois'])) $manques[] = 'la durée de réalisation';
    if (trim((string)$f['dimensions']) === '') $manques[] = 'les dimensions';
    if (trim((string)$f['technique']) === '') $manques[] = 'la technique';
    return $manques;
}

/**
 * Valide la fiche et lui attribue son matricule définitif. Sûr même si plusieurs validations ont lieu en même temps :
 * le compteur de la combinaison est verrouillé et incrémenté dans la même transaction que l'attribution.
 */
function registre_attribuer_matricule(PDO $db, int $id): string
{
    $db->beginTransaction();
    try {
        $q = $db->prepare('SELECT * FROM registre_oeuvres WHERE id = ? FOR UPDATE');
        $q->execute([$id]);
        $f = $q->fetch();
        if (!$f) throw new RuntimeException('Fiche introuvable.');
        if ($f['matricule'] !== null || $f['statut'] !== 'brouillon') throw new RuntimeException('Cette œuvre a déjà un matricule : il ne peut pas être changé.');
        if ($manques = registre_manques($f)) throw new RuntimeException('Avant de valider, complétez : ' . implode(', ', $manques) . '.');

        $fin = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$f['date_finition']);
        $annee = (int)$fin->format('Y');
        $mois = (int)$fin->format('n');
        $duree = (int)$f['duree_mois'];
        if ($duree < 1 || $duree > REGISTRE_DUREE_MAX) throw new RuntimeException('La durée de réalisation doit être comprise entre 1 et 99 mois.');

        // Compteur atomique : la ligne (année, mois, durée) est verrouillée jusqu'à la fin de la transaction.
        $db->prepare('INSERT INTO registre_compteurs (annee, mois, duree, dernier) VALUES (?, ?, ?, LAST_INSERT_ID(1))
                      ON DUPLICATE KEY UPDATE dernier = LAST_INSERT_ID(dernier + 1)')->execute([$annee, $mois, $duree]);
        $numero = (int)$db->query('SELECT LAST_INSERT_ID()')->fetchColumn();
        if ($numero < 1 || $numero > REGISTRE_NUMERO_MAX) throw new RuntimeException('Numéro chronologique hors limites pour cette combinaison.');
        $matricule = registre_format_matricule($annee, $mois, $duree, $numero);

        $maintenant = date('Y-m-d H:i:s');
        $maj = $db->prepare("UPDATE registre_oeuvres SET matricule = ?, annee = ?, mois = ?, duree = ?, numero = ?, statut = 'enregistree',
                             date_enregistrement = ?, valide_le = ?, modifie_le = ? WHERE id = ? AND matricule IS NULL");
        $maj->execute([$matricule, $annee, $mois, $duree, $numero, date('Y-m-d'), $maintenant, $maintenant, $id]);
        if ($maj->rowCount() !== 1) throw new RuntimeException('Attribution impossible : la fiche a changé entre-temps.');

        registre_historique($db, $id, 'immatriculation', [
            'matricule' => $matricule, 'finition' => $f['date_finition'], 'duree_mois' => $duree,
            'duree_calculee' => $f['duree_calculee'] !== null ? (int)$f['duree_calculee'] : null,
            'justification' => $f['duree_justification'],
        ]);
        $db->commit();
        return $matricule;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/* ---------- Fiches ---------- */

function registre_fiche(PDO $db, int $id): ?array
{
    $q = $db->prepare('SELECT * FROM registre_oeuvres WHERE id = ?');
    $q->execute([$id]);
    return $q->fetch() ?: null;
}

/** Copie une image du site dans le dossier du registre (le registre garde sa photo même si l'œuvre quitte le catalogue). */
function registre_copier_photo(string $source, string $prefixe): string
{
    if (!preg_match('#^img/[a-z0-9/_-]+\.(jpg|jpeg|png|webp)$#i', $source)) return '';
    $chemin = RACINE . '/' . $source;
    if (!is_file($chemin)) return '';
    $dossier = RACINE . '/' . DOSSIER_REGISTRE;
    if (!is_dir($dossier) && !mkdir($dossier, 0755, true)) return '';
    $ext = strtolower(pathinfo($source, PATHINFO_EXTENSION));
    $nom = $prefixe . '-' . bin2hex(random_bytes(4)) . '.' . ($ext === 'jpeg' ? 'jpg' : $ext);
    return copy($chemin, $dossier . '/' . $nom) ? DOSSIER_REGISTRE . '/' . $nom : '';
}

/**
 * Crée une fiche « brouillon » pour chaque œuvre du catalogue qui n'en a pas encore
 * (les œuvres d'origine et toutes celles ajoutées ensuite). Renvoie le nombre de fiches créées.
 */
function registre_synchroniser(PDO $db): int
{
    $orphelines = $db->query('SELECT o.* FROM oeuvres o LEFT JOIN registre_oeuvres r ON r.oeuvre_id = o.id WHERE r.id IS NULL ORDER BY o.ordre, o.id')->fetchAll();
    $n = 0;
    foreach ($orphelines as $o) {
        $maintenant = date('Y-m-d H:i:s');
        $duree = registre_duree_depuis_texte((string)$o['creation']);
        $db->beginTransaction();
        try {
            $q = $db->prepare('INSERT IGNORE INTO registre_oeuvres (oeuvre_id, titre, description, technique, dimensions, duree_mois, duree_justification, informations, photo, cree_le, modifie_le)
                               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $q->execute([
                (int)$o['id'], $o['titre'], $o['texte'], $o['technique'], $o['dimensions'], $duree,
                $duree ? 'Reprise du catalogue : « ' . $o['creation'] . ' »' : '', '',
                registre_copier_photo((string)$o['image'], 'fiche'), $maintenant, $maintenant,
            ]);
            if ($q->rowCount() === 1) {
                registre_historique($db, (int)$db->lastInsertId(), 'creation', ['origine' => 'catalogue', 'oeuvre_catalogue' => (int)$o['id'], 'titre' => $o['titre']]);
                $n++;
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }
    return $n;
}

/* ---------- Fichiers privés (signatures) ---------- */

/** Enregistre une signature (PNG ou JPEG, fond transparent conservé) dans le dossier privé. */
function registre_enregistrer_signature(array $f): string
{
    $err = $f['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($err !== UPLOAD_ERR_OK) throw new RuntimeException('La signature n\'a pas pu être reçue (5 Mo au maximum).');
    if (!is_uploaded_file($f['tmp_name']) || $f['size'] > 5 * 1024 * 1024) throw new RuntimeException('Fichier de signature invalide ou trop lourd (5 Mo au maximum).');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    if (!in_array($mime, ['image/png', 'image/jpeg'], true)) throw new RuntimeException('La signature doit être une image PNG ou JPEG.');
    $img = @imagecreatefromstring((string)file_get_contents($f['tmp_name']));
    if (!$img) throw new RuntimeException('Image de signature illisible.');
    $l = imagesx($img); $h = imagesy($img);
    if ($l < 80 || $h < 30) throw new RuntimeException('Image de signature trop petite (80 × 30 pixels au minimum).');
    $ratio = min(1, 1600 / max($l, $h));
    $nl = (int)round($l * $ratio); $nh = (int)round($h * $ratio);
    $sortie = imagecreatetruecolor($nl, $nh);
    imagealphablending($sortie, false);
    imagesavealpha($sortie, true);
    imagefill($sortie, 0, 0, imagecolorallocatealpha($sortie, 255, 255, 255, 127));
    imagecopyresampled($sortie, $img, 0, 0, 0, 0, $nl, $nh, $l, $h);
    $dossier = RACINE . '/' . DOSSIER_PRIVE . '/signatures';
    if (!is_dir($dossier) && !mkdir($dossier, 0750, true)) throw new RuntimeException('Impossible de créer le dossier privé.');
    $nom = 'signature-' . bin2hex(random_bytes(8)) . '.png';
    if (!imagepng($sortie, $dossier . '/' . $nom, 9)) throw new RuntimeException('Impossible d\'enregistrer la signature.');
    imagedestroy($img); imagedestroy($sortie);
    return DOSSIER_PRIVE . '/signatures/' . $nom;
}

function registre_reglage(PDO $db, string $cle): string
{
    $q = $db->prepare('SELECT valeur FROM registre_reglages WHERE cle = ?');
    $q->execute([$cle]);
    return (string)($q->fetchColumn() ?: '');
}

function registre_definir_reglage(PDO $db, string $cle, string $valeur): void
{
    $db->prepare('INSERT INTO registre_reglages (cle, valeur) VALUES (?, ?) ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)')->execute([$cle, $valeur]);
}

/** Signature utilisée pour la fiche : celle de l'œuvre si elle existe, sinon la signature générale de l'artiste. */
function registre_signature_fiche(PDO $db, array $f): string
{
    $s = (string)$f['signature'] !== '' ? (string)$f['signature'] : registre_reglage($db, 'signature');
    return $s !== '' && is_file(RACINE . '/' . $s) ? $s : '';
}

function registre_chemin_prive_valide(string $chemin): bool
{
    return (bool)preg_match('#^' . DOSSIER_PRIVE . '/(signatures|certificats)/[a-zA-Z0-9._-]+\.(png|pdf)$#', $chemin);
}

/* ---------- Vérification publique ---------- */

/** Adresse publique du site (config url_site, sinon déduite de la requête). */
function url_publique(): string
{
    $fixe = trim((string)(config()['url_site'] ?? ''));
    if ($fixe !== '') return rtrim($fixe, '/') . '/';
    return preg_replace('#admin/$#', '', url_admin());
}

function url_verification(string $matricule): string
{
    return url_publique() . 'verifier.php?m=' . rawurlencode($matricule);
}

/** Certificat en vigueur (ou le plus récent) d'une fiche. */
function registre_certificat_actuel(PDO $db, int $registreId): ?array
{
    $q = $db->prepare("SELECT * FROM certificats WHERE registre_id = ? ORDER BY (statut = 'valide') DESC, version DESC LIMIT 1");
    $q->execute([$registreId]);
    return $q->fetch() ?: null;
}

/**
 * État public d'une œuvre (jamais de propriétaire ni de donnée privée).
 * etat : inconnu | valide | sans_certificat | certificat_revoque | revoquee | signalee
 */
function registre_etat_public(PDO $db, string $matricule): array
{
    $q = $db->prepare("SELECT * FROM registre_oeuvres WHERE matricule = ? AND statut <> 'brouillon'");
    $q->execute([$matricule]);
    $f = $q->fetch();
    if (!$f) return ['etat' => 'inconnu'];
    $c = registre_certificat_actuel($db, (int)$f['id']);
    $etat = match (true) {
        $f['statut'] === 'revoquee' => 'revoquee',
        $f['statut'] === 'signalee' => 'signalee',
        $c === null => 'sans_certificat',
        $c['statut'] !== 'valide' => 'certificat_revoque',
        default => 'valide',
    };
    return [
        'etat' => $etat,
        'matricule' => $f['matricule'],
        'titre' => $f['titre'],
        'artiste' => 'Lima Bamba',
        'photo' => $f['photo'],
        'finition' => registre_mois_annee((int)$f['mois'], (int)$f['annee']),
        'duree' => registre_duree_texte((int)$f['duree']),
        'dimensions' => $f['dimensions'],
        'technique' => $f['technique'],
        'materiaux' => $f['materiaux'],
        'enregistrement' => $f['date_enregistrement'],
        'motif' => in_array($f['statut'], ['revoquee', 'signalee'], true) ? $f['statut_motif'] : '', // seul le motif du statut est public
        'certificat' => $c ? ['version' => (int)$c['version'], 'emis_le' => $c['emis_le'], 'statut' => $c['statut']] : null,
    ];
}

/** Limite le nombre de vérifications publiques par visiteur (empêche de parcourir le registre automatiquement). */
function verification_autorisee(PDO $db, int $max = 30, int $fenetre = 600): bool
{
    $db->prepare('DELETE FROM verifications_publiques WHERE quand < ?')->execute([date('Y-m-d H:i:s', time() - 86400)]);
    $q = $db->prepare('SELECT COUNT(*) FROM verifications_publiques WHERE ip_hash = ? AND quand > ?');
    $q->execute([ip_hash(), date('Y-m-d H:i:s', time() - $fenetre)]);
    if ((int)$q->fetchColumn() >= $max) return false;
    $db->prepare('INSERT INTO verifications_publiques (ip_hash, quand) VALUES (?, ?)')->execute([ip_hash(), date('Y-m-d H:i:s')]);
    return true;
}
