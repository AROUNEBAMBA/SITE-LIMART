<?php
/*
 * LIMART : préparation des pages du registre et remise des fichiers privés (certificats, signatures).
 * Inclus par admin/index.php uniquement quand l'administrateur est connecté.
 */
declare(strict_types=1);
if (!defined('LIMART_ADMIN')) { http_response_code(404); exit; }

/* ---------- Fichiers privés : remis seulement après connexion ---------- */
if ($page === 'registre_fichier') {
    $type = (string)($_GET['type'] ?? '');
    $chemin = '';
    $nomTelechargement = '';
    if ($type === 'certificat') {
        $q = $db->prepare('SELECT c.fichier, c.version, r.matricule FROM certificats c JOIN registre_oeuvres r ON r.id = c.registre_id WHERE c.id = ?');
        $q->execute([(int)($_GET['id'] ?? 0)]);
        if ($c = $q->fetch()) { $chemin = (string)$c['fichier']; $nomTelechargement = 'Certificat-' . $c['matricule'] . '-v' . $c['version'] . '.pdf'; }
    } elseif ($type === 'signature') {
        $id = (int)($_GET['id'] ?? 0);
        $chemin = $id ? (string)(registre_fiche($db, $id)['signature'] ?? '') : registre_reglage($db, 'signature');
    }
    if ($chemin === '' || !registre_chemin_prive_valide($chemin) || !is_file(RACINE . '/' . $chemin)) {
        http_response_code(404);
        exit('Fichier introuvable.');
    }
    $pdf = str_ends_with($chemin, '.pdf');
    header('Content-Type: ' . ($pdf ? 'application/pdf' : 'image/png'));
    header('Content-Length: ' . filesize(RACINE . '/' . $chemin));
    header('Content-Disposition: ' . ($pdf && empty($_GET['voir']) ? 'attachment' : 'inline') . '; filename="' . ($nomTelechargement ?: basename($chemin)) . '"');
    header('Cache-Control: private, no-store');
    readfile(RACINE . '/' . $chemin);
    exit;
}

/* ---------- Liste du registre ---------- */
if ($page === 'registre') {
    $nbCrees = registre_synchroniser($db); // chaque œuvre du catalogue a sa fiche (les nouvelles arrivent en brouillon)
    $filtres = [
        'q' => trim((string)($_GET['q'] ?? '')),
        'annee' => (int)($_GET['annee'] ?? 0),
        'mois' => (int)($_GET['mois'] ?? 0),
        'duree' => (int)($_GET['duree'] ?? 0),
        'statut' => array_key_exists((string)($_GET['statut'] ?? ''), REGISTRE_STATUTS) ? (string)$_GET['statut'] : '',
    ];
    $where = [];
    $params = [];
    if ($filtres['q'] !== '') { $where[] = '(r.matricule LIKE ? OR r.titre LIKE ?)'; $params[] = '%' . $filtres['q'] . '%'; $params[] = '%' . $filtres['q'] . '%'; }
    foreach (['annee', 'mois', 'duree'] as $c) if ($filtres[$c]) { $where[] = "r.$c = ?"; $params[] = $filtres[$c]; }
    if ($filtres['statut'] !== '') { $where[] = 'r.statut = ?'; $params[] = $filtres['statut']; }
    $q = $db->prepare("SELECT r.*, (SELECT c.statut FROM certificats c WHERE c.registre_id = r.id ORDER BY (c.statut = 'valide') DESC, c.version DESC LIMIT 1) AS certif_statut,
                              (SELECT MAX(c.version) FROM certificats c WHERE c.registre_id = r.id) AS certif_version
                       FROM registre_oeuvres r" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . '
                       ORDER BY r.matricule IS NULL DESC, r.annee DESC, r.mois DESC, r.duree, r.numero, r.id');
    $q->execute($params);
    $fiches = $q->fetchAll();
    $valeursFiltres = [
        'annee' => $db->query('SELECT DISTINCT annee FROM registre_oeuvres WHERE annee IS NOT NULL ORDER BY annee DESC')->fetchAll(PDO::FETCH_COLUMN),
        'duree' => $db->query('SELECT DISTINCT duree FROM registre_oeuvres WHERE duree IS NOT NULL ORDER BY duree')->fetchAll(PDO::FETCH_COLUMN),
    ];
    $totaux = $db->query("SELECT COUNT(*) AS tout, SUM(matricule IS NOT NULL) AS immatriculees, SUM(matricule IS NULL) AS brouillons FROM registre_oeuvres")->fetch();
    $integrite = registre_verifier_historique($db);
    $signatureGenerale = registre_reglage($db, 'signature');
}

/* ---------- Fiche d'une œuvre ---------- */
if ($page === 'registre_fiche') {
    $fid = (int)($_GET['id'] ?? 0);
    $fiche = $fid ? registre_fiche($db, $fid) : null;
    if ($fid && !$fiche) aller('./?page=registre', 'Fiche introuvable.', true);
    $vr = $valeursRegistre ?? $fiche ?? [
        'id' => 0, 'titre' => '', 'description' => '', 'technique' => 'Peinture sur toile', 'materiaux' => '', 'dimensions' => '',
        'date_debut' => '', 'date_finition' => '', 'duree_mois' => '', 'duree_justification' => '', 'informations' => '', 'photo' => '', 'signature' => '',
    ];
    $verrouillee = $fiche && $fiche['matricule'] !== null;
    if ($fiche) {
        $q = $db->prepare('SELECT * FROM registre_medias WHERE registre_id = ? ORDER BY id');
        $q->execute([$fid]);
        $medias = $q->fetchAll();
        $q = $db->prepare('SELECT * FROM certificats WHERE registre_id = ? ORDER BY version DESC');
        $q->execute([$fid]);
        $certificats = $q->fetchAll();
        $q = $db->prepare('SELECT * FROM registre_provenance WHERE registre_id = ? ORDER BY COALESCE(date_evenement, DATE(cree_le)) DESC, id DESC');
        $q->execute([$fid]);
        $provenance = $q->fetchAll();
        $q = $db->prepare('SELECT * FROM registre_historique WHERE registre_id = ? ORDER BY id DESC');
        $q->execute([$fid]);
        $historique = $q->fetchAll();
        $signatureFiche = registre_signature_fiche($db, $fiche);
        $outilsCertificat = certificat_outils_installes();
        $manques = $verrouillee ? [] : registre_manques($fiche);
        $lienCatalogue = null;
        if ($fiche['oeuvre_id']) {
            $q = $db->prepare('SELECT id, titre, visible FROM oeuvres WHERE id = ?');
            $q->execute([$fiche['oeuvre_id']]);
            $lienCatalogue = $q->fetch() ?: null;
        }
        $urlVerif = $verrouillee ? url_verification((string)$fiche['matricule']) : '';
        $qrApercu = $verrouillee && $outilsCertificat ? qr_svg($urlVerif, 132) : '';
    }
}
