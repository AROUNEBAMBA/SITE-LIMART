<?php
/*
 * LIMART : certificats d'authenticité (PDF) et QR codes de vérification.
 * Bibliothèques libres embarquées dans noyau/vendor (aucune installation sur l'hébergement) :
 *   - FPDF (licence libre FPDF) pour le PDF, avec les polices du site (Cormorant Garamond, Inter ; licence OFL) ;
 *   - chillerlan/php-qrcode (licence MIT) pour le QR code.
 */
declare(strict_types=1);

require_once __DIR__ . '/commun.php';

spl_autoload_register(static function (string $classe): void {
    foreach (['chillerlan\\QRCode\\' => '/vendor/php-qrcode/src/', 'chillerlan\\Settings\\' => '/vendor/php-settings-container/src/'] as $prefixe => $dossier) {
        if (str_starts_with($classe, $prefixe)) {
            $f = __DIR__ . $dossier . str_replace('\\', '/', substr($classe, strlen($prefixe))) . '.php';
            if (is_file($f)) require $f;
            return;
        }
    }
});

function certificat_outils_installes(): bool
{
    return is_file(__DIR__ . '/vendor/fpdf/fpdf.php') && is_file(__DIR__ . '/vendor/php-qrcode/src/QRCode.php');
}

/** Matrice du QR code (true = module noir), sans marge. Correction d'erreur « M » (15 %). */
function qr_matrice(string $texte): array
{
    $options = new chillerlan\QRCode\QROptions([
        'eccLevel' => chillerlan\QRCode\Common\EccLevel::M,
        'addQuietzone' => false,
    ]);
    $m = (new chillerlan\QRCode\QRCode($options))->addByteSegment($texte)->getQRMatrix();
    $n = $m->getSize();
    $grille = [];
    for ($y = 0; $y < $n; $y++) for ($x = 0; $x < $n; $x++) $grille[$y][$x] = $m->check($x, $y);
    return $grille;
}

/** QR code en SVG (affiché dans l'espace artiste). */
function qr_svg(string $texte, int $taille = 160): string
{
    $g = qr_matrice($texte);
    $n = count($g);
    $marge = 4;
    $total = $n + 2 * $marge;
    $chemin = '';
    foreach ($g as $y => $ligne) foreach ($ligne as $x => $noir) if ($noir) $chemin .= 'M' . ($x + $marge) . ' ' . ($y + $marge) . 'h1v1h-1z';
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $total . ' ' . $total . '" width="' . $taille . '" height="' . $taille . '" shape-rendering="crispEdges" role="img" aria-label="QR code de vérification">'
        . '<rect width="100%" height="100%" fill="#fff"/><path fill="#000" d="' . $chemin . '"/></svg>';
}

/** QR code en PNG (GD), utilisé par les tests de lecture. */
function qr_png(string $texte, int $module = 8): string
{
    $g = qr_matrice($texte);
    $n = count($g);
    $marge = 4;
    $taille = ($n + 2 * $marge) * $module;
    $img = imagecreatetruecolor($taille, $taille);
    $blanc = imagecolorallocate($img, 255, 255, 255);
    $noir = imagecolorallocate($img, 0, 0, 0);
    imagefill($img, 0, 0, $blanc);
    foreach ($g as $y => $ligne) foreach ($ligne as $x => $v) if ($v) {
        imagefilledrectangle($img, ($x + $marge) * $module, ($y + $marge) * $module, ($x + $marge + 1) * $module - 1, ($y + $marge + 1) * $module - 1, $noir);
    }
    ob_start();
    imagepng($img);
    imagedestroy($img);
    return (string)ob_get_clean();
}

/** Texte UTF-8 → encodage des polices du PDF (Windows-1252 : couvre le français, œ, €, « »). */
function pdf_texte(string $s): string
{
    $s = str_replace(["\u{2019}", "\u{202F}", "\u{00A0}"], ["'", ' ', ' '], $s);
    return (string)iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $s);
}

function date_fr(string $date): string
{
    $t = strtotime($date);
    return $t ? (int)date('j', $t) . (date('j', $t) === '1' ? 'er' : '') . ' ' . MOIS_FR[(int)date('n', $t)] . ' ' . date('Y', $t) : '';
}

/** Données imprimées sur le certificat (leur empreinte figure sur le document). */
function certificat_donnees(array $f, int $version, string $emisLe): array
{
    return [
        'matricule' => $f['matricule'],
        'version' => $version,
        'titre' => $f['titre'],
        'artiste' => 'Lima Bamba',
        'finition' => registre_mois_annee((int)$f['mois'], (int)$f['annee']),
        'duree' => registre_duree_texte((int)$f['duree']),
        'dimensions' => $f['dimensions'],
        'technique' => $f['technique'],
        'materiaux' => $f['materiaux'],
        'enregistrement' => (string)$f['date_enregistrement'],
        'emission' => substr($emisLe, 0, 10),
        'verification' => url_verification((string)$f['matricule']),
    ];
}

/** Fabrique le PDF du certificat (A4, fond blanc, typographie noire) et renvoie son contenu. */
function certificat_pdf(array $d, string $photo, string $signature, string $empreinteDonnees): string
{
    require_once __DIR__ . '/vendor/fpdf/fpdf.php';
    $pdf = new FPDF('P', 'mm', 'A4');
    // Polices du site (Cormorant Garamond, Inter) si elles ont été converties pour FPDF ;
    // sinon les polices classiques du PDF (Times, Helvetica), toujours disponibles.
    $polices = __DIR__ . '/vendor/fpdf/font/';
    $serif = 'Times';
    $sans = 'Helvetica';
    if (is_file($polices . 'CormorantGaramond-Regular.php') && is_file($polices . 'Inter-Regular.php')) {
        $pdf->AddFont('Cormorant', '', 'CormorantGaramond-Regular.php', $polices);
        $pdf->AddFont('Cormorant', 'I', 'CormorantGaramond-Italic.php', $polices);
        $pdf->AddFont('Cormorant', 'B', 'CormorantGaramond-Medium.php', $polices);
        $pdf->AddFont('Inter', '', 'Inter-Regular.php', $polices);
        $pdf->AddFont('Inter', 'B', 'Inter-Medium.php', $polices);
        $serif = 'Cormorant';
        $sans = 'Inter';
    }
    $pdf->SetTitle('Certificat d\'authenticité ' . $d['matricule'], true);
    $pdf->SetAuthor('LIMART · Lima Bamba', true);
    $pdf->SetSubject('Certificat d\'authenticité de l\'œuvre « ' . $d['titre'] . ' »', true);
    $pdf->SetCreator('Registre LIMART', true);
    $pdf->SetAutoPageBreak(false);
    $pdf->SetMargins(0, 0, 0);
    $pdf->AddPage();
    $W = 210;
    $centre = fn(float $y, string $texte, float $h = 6) => [$pdf->SetXY(20, $y), $pdf->Cell($W - 40, $h, pdf_texte($texte), 0, 0, 'C')];

    // Cadre : double filet fin
    $pdf->SetDrawColor(10, 10, 10);
    $pdf->SetLineWidth(0.5);
    $pdf->Rect(9, 9, $W - 18, 279);
    $pdf->SetLineWidth(0.15);
    $pdf->Rect(11.5, 11.5, $W - 23, 274);

    // En-tête
    $pdf->SetTextColor(10, 10, 10);
    $pdf->SetFont($serif, 'B', 27);
    $centre(19, 'L I M A R T', 11);
    $pdf->SetFont($sans, '', 6.6);
    $pdf->SetTextColor(110, 110, 110);
    $centre(31, 'MAISON D\'ART   ·   REGISTRE OFFICIEL DES ŒUVRES DE LIMA BAMBA', 4);
    $pdf->SetLineWidth(0.2);
    $pdf->Line($W / 2 - 18, 38.5, $W / 2 + 18, 38.5);
    $pdf->SetTextColor(10, 10, 10);
    $pdf->SetFont($serif, 'I', 25);
    $centre(41, 'Certificat d\'authenticité', 12);

    // Photographie de l'œuvre
    $y = 57;
    $info = @getimagesize(RACINE . '/' . $photo);
    if ($info && $info[0] > 0) {
        $maxL = 118; $maxH = 78;
        $r = min($maxL / $info[0], $maxH / $info[1]);
        $l = $info[0] * $r; $h = $info[1] * $r;
        $pdf->Image(RACINE . '/' . $photo, ($W - $l) / 2, $y + ($maxH - $h) / 2, $l, $h);
    }
    $y += 82;

    // Titre, artiste, matricule
    $pdf->SetFont($serif, 'B', 21);
    $centre($y, $d['titre'], 9);
    $pdf->SetFont($serif, 'I', 13);
    $pdf->SetTextColor(70, 70, 70);
    $centre($y + 9, 'Lima Bamba', 6);
    $pdf->SetTextColor(110, 110, 110);
    $pdf->SetFont($sans, '', 6.3);
    $centre($y + 18, 'MATRICULE OFFICIEL', 4);
    $pdf->SetTextColor(10, 10, 10);
    $pdf->SetFont($sans, 'B', 14);
    $lm = $pdf->GetStringWidth(pdf_texte($d['matricule'])) + 16;
    $pdf->SetLineWidth(0.25);
    $pdf->Rect(($W - $lm) / 2, $y + 22.5, $lm, 10);
    $centre($y + 23.5, $d['matricule'], 8);
    $y += 38;

    // Fiche
    $lignes = [
        ['Année et mois de finition', ucfirst($d['finition'])],
        ['Durée de réalisation', $d['duree']],
        ['Dimensions', $d['dimensions']],
        ['Technique', $d['technique']],
        ['Matériaux', $d['materiaux'] !== '' ? $d['materiaux'] : '—'],
        ['Enregistrement au registre', date_fr($d['enregistrement'])],
        ['Émission du certificat', date_fr($d['emission']) . ($d['version'] > 1 ? '  (réédition n° ' . $d['version'] . ')' : '')],
    ];
    $x0 = 38; $l0 = $W - 76;
    $pdf->SetDrawColor(205, 205, 205);
    $pdf->SetLineWidth(0.15);
    foreach ($lignes as $i => [$label, $valeur]) {
        $yy = $y + $i * 6.4;
        $pdf->Line($x0, $yy, $x0 + $l0, $yy);
        $pdf->SetXY($x0, $yy + 0.6);
        $pdf->SetFont($sans, '', 7.6);
        $pdf->SetTextColor(110, 110, 110);
        $pdf->Cell(58, 5.2, pdf_texte($label));
        $pdf->SetFont($serif, 'B', 11);
        $pdf->SetTextColor(10, 10, 10);
        $pdf->Cell($l0 - 58, 5.2, pdf_texte($valeur), 0, 0, 'R');
    }
    $y += count($lignes) * 6.4;
    $pdf->Line($x0, $y, $x0 + $l0, $y);

    // Attestation
    $pdf->SetFont($serif, 'I', 11);
    $pdf->SetTextColor(40, 40, 40);
    $pdf->SetXY($x0, $y + 4);
    $pdf->MultiCell($l0, 4.8, pdf_texte('LIMART atteste que l\'œuvre décrite ci-dessus est une œuvre originale et unique de Lima Bamba, enregistrée au registre officiel LIMART sous le matricule indiqué. Ce certificat doit accompagner l\'œuvre lors de toute cession.'), 0, 'C');
    $y += 21;

    // Signature (à gauche) et QR code (à droite)
    $pdf->SetDrawColor(10, 10, 10);
    $sig = @getimagesize(RACINE . '/' . $signature);
    if ($sig && $sig[0] > 0) {
        $r = min(52 / $sig[0], 20 / $sig[1]);
        $pdf->Image(RACINE . '/' . $signature, 38 + (60 - $sig[0] * $r) / 2, $y + 21 - $sig[1] * $r, $sig[0] * $r, $sig[1] * $r);
    }
    $pdf->SetLineWidth(0.2);
    $pdf->Line(38, $y + 23, 98, $y + 23);
    $pdf->SetXY(38, $y + 24.5);
    $pdf->SetFont($sans, '', 6.8);
    $pdf->SetTextColor(110, 110, 110);
    $pdf->Cell(60, 4, pdf_texte('Signature de l\'artiste'), 0, 0, 'C');

    $qr = qr_matrice($d['verification']);
    $n = count($qr);
    $taille = 27;
    $module = $taille / $n;
    $qx = $W - 38 - $taille; $qy = $y;
    $pdf->SetFillColor(0, 0, 0);
    foreach ($qr as $ry => $ligne) foreach ($ligne as $rx => $noir) if ($noir) $pdf->Rect($qx + $rx * $module, $qy + $ry * $module, $module + 0.01, $module + 0.01, 'F');
    $pdf->SetXY($qx - 14, $qy + $taille + 1.2);
    $pdf->SetFont($sans, '', 6.8);
    $pdf->Cell($taille + 14, 4, pdf_texte('Vérifier l\'authenticité'), 0, 0, 'R');

    // Pied : adresse de vérification et empreinte des données
    $pdf->SetTextColor(120, 120, 120);
    $pdf->SetFont($sans, '', 5.9);
    $centre(272.5, $d['verification'], 3.5);
    $centre(276, 'Empreinte des données (SHA-256) : ' . $empreinteDonnees, 3.5);
    $centre(279.5, 'Document enregistré au registre LIMART : toute modification de ce fichier est détectable sur la page de vérification.', 3.5);

    return $pdf->Output('S');
}

/**
 * Émet (ou réédite) le certificat d'une œuvre immatriculée. Le matricule ne change jamais ;
 * l'ancien certificat éventuel passe au statut « remplacé ».
 */
function certificat_emettre(PDO $db, int $registreId, string $motif = ''): array
{
    if (!certificat_outils_installes()) throw new RuntimeException('Les outils de certificat (PDF, QR code) ne sont pas installés sur le serveur.');
    $dossier = RACINE . '/' . DOSSIER_PRIVE . '/certificats';
    if (!is_dir($dossier) && !mkdir($dossier, 0750, true)) throw new RuntimeException('Impossible de créer le dossier privé des certificats.');
    $fichier = null;
    $db->beginTransaction();
    try {
        $q = $db->prepare('SELECT * FROM registre_oeuvres WHERE id = ? FOR UPDATE');
        $q->execute([$registreId]);
        $f = $q->fetch();
        if (!$f || $f['matricule'] === null) throw new RuntimeException('L\'œuvre doit d\'abord être validée et recevoir son matricule.');
        if ($f['statut'] !== 'enregistree') throw new RuntimeException('Impossible d\'émettre un certificat pour une œuvre ' . mb_strtolower(REGISTRE_STATUTS[$f['statut']] ?? $f['statut']) . '.');
        $signature = registre_signature_fiche($db, $f);
        if ($signature === '') throw new RuntimeException('Ajoutez d\'abord la signature de l\'artiste (Registre > Signature de l\'artiste).');
        if ((string)$f['photo'] === '' || !is_file(RACINE . '/' . $f['photo'])) throw new RuntimeException('La photographie principale est introuvable.');

        $q = $db->prepare('SELECT COALESCE(MAX(version), 0) + 1 FROM certificats WHERE registre_id = ?');
        $q->execute([$registreId]);
        $version = (int)$q->fetchColumn();
        if ($version > 1 && trim($motif) === '') throw new RuntimeException('Indiquez le motif de la réédition.');
        $emisLe = date('Y-m-d H:i:s');
        $donnees = certificat_donnees($f, $version, $emisLe);
        $empreinteDonnees = hash('sha256', json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $pdf = certificat_pdf($donnees, (string)$f['photo'], $signature, $empreinteDonnees);
        $empreinte = hash('sha256', $pdf);

        $nom = $f['matricule'] . '-v' . $version . '-' . bin2hex(random_bytes(12)) . '.pdf';
        $fichier = $dossier . '/' . $nom;
        if (file_put_contents($fichier, $pdf) !== strlen($pdf)) throw new RuntimeException('Impossible d\'enregistrer le certificat.');

        $db->prepare("UPDATE certificats SET statut = 'remplace', change_le = ? WHERE registre_id = ? AND statut = 'valide'")->execute([$emisLe, $registreId]);
        $db->prepare('INSERT INTO certificats (registre_id, version, statut, emis_le, fichier, empreinte, empreinte_donnees, motif) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$registreId, $version, 'valide', $emisLe, DOSSIER_PRIVE . '/certificats/' . $nom, $empreinte, $empreinteDonnees, mb_substr(trim($motif), 0, 255)]);
        registre_historique($db, $registreId, $version === 1 ? 'certificat_emis' : 'certificat_reedite', [
            'version' => $version, 'empreinte_pdf' => $empreinte, 'empreinte_donnees' => $empreinteDonnees, 'motif' => trim($motif),
        ]);
        $db->commit();
        return ['version' => $version, 'empreinte' => $empreinte, 'fichier' => DOSSIER_PRIVE . '/certificats/' . $nom];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($fichier && is_file($fichier)) @unlink($fichier);
        throw $e;
    }
}

function certificat_revoquer(PDO $db, int $certificatId, string $motif): void
{
    if (trim($motif) === '') throw new RuntimeException('Indiquez le motif de la révocation.');
    $db->beginTransaction();
    try {
        $q = $db->prepare('SELECT * FROM certificats WHERE id = ? FOR UPDATE');
        $q->execute([$certificatId]);
        $c = $q->fetch();
        if (!$c || $c['statut'] !== 'valide') throw new RuntimeException('Seul le certificat en vigueur peut être révoqué.');
        $db->prepare("UPDATE certificats SET statut = 'revoque', motif = ?, change_le = ? WHERE id = ?")->execute([mb_substr(trim($motif), 0, 255), date('Y-m-d H:i:s'), $certificatId]);
        registre_historique($db, (int)$c['registre_id'], 'certificat_revoque', ['version' => (int)$c['version'], 'motif' => trim($motif)]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** Certificat correspondant exactement à un fichier PDF (empreinte SHA-256), ou null. */
function certificat_par_empreinte(PDO $db, string $empreinte): ?array
{
    $q = $db->prepare('SELECT c.*, r.matricule, r.titre, r.statut AS statut_oeuvre FROM certificats c JOIN registre_oeuvres r ON r.id = c.registre_id WHERE c.empreinte = ?');
    $q->execute([$empreinte]);
    return $q->fetch() ?: null;
}
