<?php
/*
 * LIMART : vérification publique de l'authenticité d'une œuvre (matricule, QR code, fichier PDF du certificat).
 * N'affiche jamais de donnée privée (propriétaires, acheteurs, prix, notes).
 */
declare(strict_types=1);
require __DIR__ . '/noyau/certificat.php';

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Frame-Options: DENY');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; img-src 'self' data:; script-src 'none'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

// Langue de la page : anglais (principal), français ou espagnol.
$L = langue_visiteur();
$TR = [
    'Trop de vérifications depuis votre connexion. Réessayez dans quelques minutes.' => ['Too many verifications from your connection. Please try again in a few minutes.', 'Demasiadas verificaciones desde su conexión. Vuelva a intentarlo en unos minutos.'],
    'Choisissez le fichier PDF du certificat (15 Mo au maximum).' => ['Choose the certificate PDF file (15 MB maximum).', 'Elija el archivo PDF del certificado (15 MB como máximo).'],
    'Ce fichier n\'est pas un PDF.' => ['This file is not a PDF.', 'Este archivo no es un PDF.'],
    'La vérification est momentanément indisponible. Contactez LIMART au 06 17 86 02 12.' => ['Verification is temporarily unavailable. Contact LIMART on +33 6 17 86 02 12.', 'La verificación no está disponible por el momento. Contacte con LIMART en el +33 6 17 86 02 12.'],
    'Œuvre authentique' => ['Authentic work', 'Obra auténtica'],
    'Cette œuvre est inscrite au registre officiel LIMART et son certificat d\'authenticité est en vigueur.' => ['This work is recorded in the official LIMART register and its certificate of authenticity is valid.', 'Esta obra está inscrita en el registro oficial LIMART y su certificado de autenticidad está vigente.'],
    'Œuvre enregistrée' => ['Registered work', 'Obra registrada'],
    'Cette œuvre est inscrite au registre officiel LIMART. Aucun certificat d\'authenticité n\'a encore été émis.' => ['This work is recorded in the official LIMART register. No certificate of authenticity has been issued yet.', 'Esta obra está inscrita en el registro oficial LIMART. Aún no se ha emitido ningún certificado de autenticidad.'],
    'Certificat révoqué' => ['Certificate revoked', 'Certificado revocado'],
    'Cette œuvre est inscrite au registre, mais son certificat n\'est plus valide. Contactez LIMART avant toute transaction.' => ['This work is recorded in the register, but its certificate is no longer valid. Contact LIMART before any transaction.', 'Esta obra está inscrita en el registro, pero su certificado ya no es válido. Contacte con LIMART antes de cualquier transacción.'],
    'Œuvre signalée' => ['Work flagged', 'Obra señalada'],
    'Cette œuvre fait l\'objet d\'un signalement. Contactez LIMART avant toute transaction.' => ['This work has been flagged. Contact LIMART before any transaction.', 'Esta obra ha sido objeto de una alerta. Contacte con LIMART antes de cualquier transacción.'],
    'Inscription révoquée' => ['Registration revoked', 'Inscripción revocada'],
    'L\'inscription de cette œuvre au registre LIMART a été révoquée.' => ['This work\'s entry in the LIMART register has been revoked.', 'La inscripción de esta obra en el registro LIMART ha sido revocada.'],
    'Matricule inconnu' => ['Unknown registration number', 'Matrícula desconocida'],
    'Aucune œuvre n\'est enregistrée sous ce matricule au registre LIMART. Vérifiez la saisie.' => ['No work is registered under this number in the LIMART register. Please check what you entered.', 'Ninguna obra está registrada con esta matrícula en el registro LIMART. Compruebe lo que ha escrito.'],
    'Format invalide' => ['Invalid format', 'Formato no válido'],
    'Un matricule LIMART s\'écrit LIM-AAAA-MM-DD-NNN, par exemple LIM-2026-09-03-001.' => ['A LIMART registration number is written LIM-YYYY-MM-DD-NNN, for example LIM-2026-09-03-001.', 'Una matrícula LIMART se escribe LIM-AAAA-MM-DD-NNN, por ejemplo LIM-2026-09-03-001.'],
    'en vigueur' => ['valid', 'vigente'],
    'remplacé par une version plus récente' => ['replaced by a more recent version', 'sustituido por una versión más reciente'],
    'révoqué' => ['revoked', 'revocado'],
    'Vérification d\'authenticité' => ['Authenticity verification', 'Verificación de autenticidad'],
    'Vérifiez l\'authenticité d\'une œuvre de Lima Bamba : matricule officiel LIMART, certificat d\'authenticité et QR code.' => ['Verify the authenticity of a work by Lima Bamba: official LIMART registration number, certificate of authenticity and QR code.', 'Verifique la autenticidad de una obra de Lima Bamba: matrícula oficial LIMART, certificado de autenticidad y código QR.'],
    '← La collection' => ['← The collection', '← La colección'],
    'Saisissez le matricule officiel inscrit sur le certificat (ou scannez son QR code) pour consulter la fiche de l\'œuvre au registre LIMART.' => ['Enter the official registration number shown on the certificate (or scan its QR code) to view the work\'s record in the LIMART register.', 'Introduzca la matrícula oficial que figura en el certificado (o escanee su código QR) para consultar la ficha de la obra en el registro LIMART.'],
    'Matricule de l\'œuvre' => ['Work registration number', 'Matrícula de la obra'],
    'Vérifier' => ['Verify', 'Verificar'],
    'Fichier authentique et en vigueur' => ['Authentic and valid file', 'Archivo auténtico y vigente'],
    'Fichier authentique, mais plus en vigueur' => ['Authentic file, but no longer valid', 'Archivo auténtico, pero ya no vigente'],
    'Fichier non reconnu' => ['File not recognised', 'Archivo no reconocido'],
    'Ce fichier ne correspond à aucun certificat émis par LIMART. Il a pu être modifié, même légèrement. Contactez LIMART avant toute transaction.' => ['This file does not match any certificate issued by LIMART. It may have been modified, even slightly. Contact LIMART before any transaction.', 'Este archivo no corresponde a ningún certificado emitido por LIMART. Puede haber sido modificado, aunque sea ligeramente. Contacte con LIMART antes de cualquier transacción.'],
    'Motif :' => ['Reason:', 'Motivo:'],
    'œuvre de Lima Bamba' => ['work by Lima Bamba', 'obra de Lima Bamba'],
    'Année et mois de finition' => ['Completed', 'Finalización'],
    'Durée de réalisation' => ['Time to create', 'Tiempo de realización'],
    'Dimensions' => ['Dimensions', 'Dimensiones'],
    'Technique' => ['Technique', 'Técnica'],
    'Matériaux' => ['Materials', 'Materiales'],
    'Inscription au registre' => ['Entered in the register', 'Inscripción en el registro'],
    'Certificat' => ['Certificate', 'Certificado'],
    'non émis' => ['not issued', 'no emitido'],
    'Vérifier un fichier de certificat' => ['Verify a certificate file', 'Verificar un archivo de certificado'],
    'Déposez le PDF reçu : s\'il a été modifié, même d\'un seul caractère, il ne sera pas reconnu. Le fichier n\'est pas conservé.' => ['Upload the PDF you received: if it has been modified, even by a single character, it will not be recognised. The file is not kept.', 'Suba el PDF recibido: si ha sido modificado, aunque sea en un solo carácter, no será reconocido. El archivo no se conserva.'],
    'Fichier PDF du certificat' => ['Certificate PDF file', 'Archivo PDF del certificado'],
    'Vérifier le fichier' => ['Verify the file', 'Verificar el archivo'],
    'LIMART · Registre officiel des œuvres de Lima Bamba · Les informations des propriétaires et des collectionneurs ne sont jamais publiées.' => ['LIMART · Official register of the works of Lima Bamba · Information about owners and collectors is never published.', 'LIMART · Registro oficial de las obras de Lima Bamba · La información de los propietarios y coleccionistas nunca se publica.'],
    '06 17 86 02 12' => ['+33 6 17 86 02 12', '+33 6 17 86 02 12'],
    'Peinture sur toile' => ['Painting on canvas', 'Pintura sobre lienzo'],
    'Acrylique sur toile' => ['Acrylic on canvas', 'Acrílico sobre lienzo'],
    'Huile sur toile' => ['Oil on canvas', 'Óleo sobre lienzo'],
    'Technique mixte sur toile' => ['Mixed media on canvas', 'Técnica mixta sobre lienzo'],
];
$t = fn(string $fr): string => $L === 'fr' ? $fr : ($TR[$fr][$L === 'en' ? 0 : 1] ?? $fr);
// Dates et durées dans la langue de la page.
$MOIS = ['en' => [1 => 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
         'es' => [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre']];
$date = function (string $d) use ($L, $MOIS): string {
    if ($L === 'fr') return date_fr($d);
    $x = strtotime($d); if (!$x) return '';
    $m = $MOIS[$L][(int)date('n', $x)];
    return $L === 'en' ? date('j', $x) . ' ' . $m . ' ' . date('Y', $x) : date('j', $x) . ' de ' . $m . ' de ' . date('Y', $x);
};
$moisAnnee = function (string $s) use ($L, $MOIS): string {
    if ($L === 'fr' || !preg_match('/^(\S+) (\d{4})$/u', $s, $r) || !($k = array_search(mb_strtolower($r[1]), MOIS_FR, true))) return ucfirst($s);
    return $L === 'en' ? $MOIS['en'][$k] . ' ' . $r[2] : ucfirst($MOIS['es'][$k]) . ' de ' . $r[2];
};
$duree = function (string $s) use ($L): string {
    if ($L === 'fr' || !preg_match('/^(\d+) mois$/u', $s, $r)) return $s;
    $n = (int)$r[1];
    return $L === 'en' ? $n . ' month' . ($n > 1 ? 's' : '') : $n . ' mes' . ($n > 1 ? 'es' : '');
};
$q = fn(string $s): string => ['en' => '“' . $s . '”', 'fr' => '« ' . $s . ' »', 'es' => '«' . $s . '»'][$L];

$saisi = strtoupper(trim((string)($_GET['m'] ?? '')));
$saisi = preg_replace('/[^A-Z0-9-]/', '', $saisi) ?? '';
$resultat = null;
$fichier = null;
$erreur = null;

try {
    $db = db();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $f = $_FILES['certificat'] ?? null;
        if (!verification_autorisee($db, 10)) {
            $erreur = $t('Trop de vérifications depuis votre connexion. Réessayez dans quelques minutes.');
        } elseif (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
            $erreur = $t('Choisissez le fichier PDF du certificat (15 Mo au maximum).');
        } elseif ($f['size'] > 15 * 1024 * 1024 || (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']) !== 'application/pdf') {
            $erreur = $t('Ce fichier n\'est pas un PDF.');
        } else {
            // Le fichier n'est jamais conservé : seule son empreinte est comparée au registre.
            $c = certificat_par_empreinte($db, hash_file('sha256', $f['tmp_name']));
            $fichier = $c ? ['trouve' => true, 'matricule' => $c['matricule'], 'titre' => $c['titre'], 'version' => (int)$c['version'], 'emis_le' => $c['emis_le'], 'statut' => $c['statut'], 'statut_oeuvre' => $c['statut_oeuvre']] : ['trouve' => false];
            if ($c) $saisi = $c['matricule'];
        }
    }
    if ($saisi !== '') {
        if (!registre_matricule_valide($saisi)) {
            $resultat = ['etat' => 'format'];
        } elseif ($_SERVER['REQUEST_METHOD'] !== 'POST' && !verification_autorisee($db)) {
            $erreur = $t('Trop de vérifications depuis votre connexion. Réessayez dans quelques minutes.');
        } else {
            $resultat = registre_etat_public($db, $saisi);
        }
    }
} catch (Throwable $e) {
    error_log('[LIMART] verifier.php : ' . $e->getMessage());
    http_response_code(503);
    $erreur = $t('La vérification est momentanément indisponible. Contactez LIMART au 06 17 86 02 12.');
}

$etats = [
    'valide' => ['ok', '✓', 'Œuvre authentique', 'Cette œuvre est inscrite au registre officiel LIMART et son certificat d\'authenticité est en vigueur.'],
    'sans_certificat' => ['info', 'ⓘ', 'Œuvre enregistrée', 'Cette œuvre est inscrite au registre officiel LIMART. Aucun certificat d\'authenticité n\'a encore été émis.'],
    'certificat_revoque' => ['alerte', '!', 'Certificat révoqué', 'Cette œuvre est inscrite au registre, mais son certificat n\'est plus valide. Contactez LIMART avant toute transaction.'],
    'signalee' => ['alerte', '!', 'Œuvre signalée', 'Cette œuvre fait l\'objet d\'un signalement. Contactez LIMART avant toute transaction.'],
    'revoquee' => ['ko', '✕', 'Inscription révoquée', 'L\'inscription de cette œuvre au registre LIMART a été révoquée.'],
    'inconnu' => ['ko', '?', 'Matricule inconnu', 'Aucune œuvre n\'est enregistrée sous ce matricule au registre LIMART. Vérifiez la saisie.'],
    'format' => ['ko', '?', 'Format invalide', 'Un matricule LIMART s\'écrit LIM-AAAA-MM-DD-NNN, par exemple LIM-2026-09-03-001.'],
];
$statutsCertif = ['valide' => $t('en vigueur'), 'remplace' => $t('remplacé par une version plus récente'), 'revoque' => $t('révoqué')];
$etats = array_map(fn($x) => [$x[0], $x[1], $t($x[2]), $t($x[3])], $etats);
// Liens vers la même page dans une autre langue.
$autreLangue = function (string $l) use ($saisi): string { return '?' . http_build_query(array_filter(['m' => $saisi, 'lang' => $l])); };
$e = fn($s) => h((string)$s);
?>
<!DOCTYPE html>
<html lang="<?= $L ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php if ($saisi !== ''): ?><meta name="robots" content="noindex"><?php endif; ?>
<title><?= $resultat && isset($resultat['titre']) ? $e($resultat['titre']) . ' · ' . $e($resultat['matricule']) . ' · ' : '' ?><?= $e($t('Vérification d\'authenticité')) ?> · LIMART</title>
<meta name="description" content="<?= $e($t('Vérifiez l\'authenticité d\'une œuvre de Lima Bamba : matricule officiel LIMART, certificat d\'authenticité et QR code.')) ?>">
<link rel="icon" type="image/png" href="img/favicon-32.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,400;0,500;1,400&family=Inter:wght@300;400;500&display=swap" rel="stylesheet">
<style>
:root{--ink:#0a0a0a;--soft:#6b6b6b;--line:#e6e6e6}
*{box-sizing:border-box;min-width:0}
body{margin:0;background:#fff;color:var(--ink);font:300 16px/1.65 Inter,Arial,sans-serif}
h1,h2,h3{font-family:"Cormorant Garamond",Georgia,serif;font-weight:400;margin:0;line-height:1.1}
a{color:inherit}
.wrap{max-width:880px;margin:0 auto;padding:0 24px}
.contact-haut{background:var(--ink);color:#fff;text-align:center;font-size:14px;padding:8px 12px}
.contact-haut a{color:#fff;text-decoration:none;margin:0 12px;font-weight:500}
header{border-bottom:1px solid var(--line)}
header .wrap{display:flex;justify-content:space-between;align-items:center;min-height:64px;gap:12px;flex-wrap:wrap}
.logo{font-family:"Cormorant Garamond",serif;font-size:26px;letter-spacing:.18em;text-decoration:none}
header nav{display:flex;align-items:center;gap:18px}
header nav a{font-size:14px;color:var(--soft);text-decoration:none}
.langues{display:flex;gap:4px}.langues a{font-size:11px;letter-spacing:.12em;border:1px solid var(--line);padding:4px 7px;color:var(--soft)}
.langues a[aria-current]{background:var(--ink);border-color:var(--ink);color:#fff}
main{padding:56px 0 80px}
.intro{text-align:center;margin-bottom:34px}
.intro h1{font-size:clamp(36px,5vw,54px)}
.intro p{color:var(--soft);margin:12px auto 0;max-width:560px}
.recherche{display:flex;gap:0;max-width:560px;margin:0 auto 40px;border:1px solid var(--ink)}
.recherche input{flex:1;border:0;padding:14px 16px;font:500 17px Inter,monospace;letter-spacing:.05em;text-transform:uppercase;min-width:0}
.recherche input:focus{outline:2px solid var(--ink);outline-offset:-3px}
.recherche button,.btn{background:var(--ink);color:#fff;border:1px solid var(--ink);padding:12px 22px;font:400 15px Inter,sans-serif;cursor:pointer}
.verdict{display:flex;gap:16px;align-items:flex-start;padding:20px 22px;border:1px solid;margin-bottom:22px}
.verdict .icone{flex:none;width:42px;height:42px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:21px;font-weight:500;color:#fff}
.verdict h2{font-size:30px}
.verdict p{margin:4px 0 0}
.verdict.ok{border-color:#9fcfa3;background:#f1f9f1}.verdict.ok .icone{background:#2e7d32}
.verdict.info{border-color:#c9d4e6;background:#f3f6fb}.verdict.info .icone{background:#3b5b8c}
.verdict.alerte{border-color:#e7c27a;background:#fdf7ea}.verdict.alerte .icone{background:#a46a00}
.verdict.ko{border-color:#e2b4b5;background:#fbeeee}.verdict.ko .icone{background:#a4161a}
.motif{margin-top:8px;font-size:14px}
.fiche{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.1fr);gap:36px;align-items:start;border:1px solid var(--line);padding:28px}
.fiche img{width:100%;height:auto;display:block;border:1px solid var(--line)}
.fiche h3{font-size:34px}
.fiche .artiste{font-family:"Cormorant Garamond",serif;font-style:italic;font-size:20px;color:#444;margin:4px 0 16px}
.mat{display:inline-block;font:500 17px Inter,monospace;letter-spacing:.06em;border:1px solid var(--ink);padding:6px 12px;margin-bottom:18px}
dl{margin:0;border-top:1px solid var(--line)}
dl div{display:flex;justify-content:space-between;gap:16px;padding:9px 0;border-bottom:1px solid var(--line);font-size:15px}
dt{color:var(--soft)}dd{margin:0;text-align:right;font-weight:400}
.pdf{margin-top:46px;border-top:1px solid var(--line);padding-top:34px}
.pdf h2{font-size:30px;margin-bottom:6px}
.pdf p{color:var(--soft);margin:0 0 16px}
.pdf form{display:flex;gap:12px;flex-wrap:wrap;align-items:center}
.erreur{padding:12px 16px;border:1px solid #e2b4b5;background:#fbeeee;color:#a4161a;margin-bottom:22px}
footer{border-top:1px solid var(--line);padding:30px 0;font-size:13px;color:var(--soft);text-align:center}
@media(max-width:767.98px){main{padding:36px 0 60px}.fiche{grid-template-columns:minmax(0,1fr);padding:18px;gap:22px}.verdict h2{font-size:25px}.contact-haut a{display:inline-block;margin:0 8px}}
@media(max-width:575.98px){.wrap{padding:0 16px}.recherche{flex-direction:column}.recherche button{width:100%}}
</style>
</head>
<body>
<div class="contact-haut"><a href="tel:+33617860212"><?= $e($t('06 17 86 02 12')) ?></a><a href="mailto:contactlimart@gmail.com">contactlimart@gmail.com</a></div>
<header><div class="wrap"><a class="logo" href="./">LIMART</a><nav><a href="./?lang=<?= $L ?>#collection"><?= $e($t('← La collection')) ?></a><span class="langues" role="group" aria-label="Language"><?php foreach (['en' => 'EN', 'fr' => 'FR', 'es' => 'ES'] as $cl => $nomL): ?><a href="<?= $e($autreLangue($cl)) ?>" lang="<?= $cl ?>"<?= $cl === $L ? ' aria-current="true"' : '' ?>><?= $nomL ?></a><?php endforeach; ?></span></nav></div></header>
<main><div class="wrap">
  <div class="intro">
    <h1><?= $e($t('Vérification d\'authenticité')) ?></h1>
    <p><?= $e($t('Saisissez le matricule officiel inscrit sur le certificat (ou scannez son QR code) pour consulter la fiche de l\'œuvre au registre LIMART.')) ?></p>
  </div>
  <form class="recherche" method="get" role="search">
    <label for="m" style="position:absolute;left:-9999px"><?= $e($t('Matricule de l\'œuvre')) ?></label>
    <input id="m" name="m" value="<?= $e($saisi) ?>" placeholder="LIM-2026-09-03-001" maxlength="24" autocomplete="off" spellcheck="false" required>
    <?php if (isset($_GET['lang'])): ?><input type="hidden" name="lang" value="<?= $L ?>"><?php endif; ?>
    <button type="submit"><?= $e($t('Vérifier')) ?></button>
  </form>

  <?php if ($erreur): ?><div class="erreur" role="alert"><?= $e($erreur) ?></div><?php endif; ?>

  <?php if ($fichier): ?>
    <?php if ($fichier['trouve']): $fv = $fichier['statut'] === 'valide' && $fichier['statut_oeuvre'] === 'enregistree'; ?>
      <div class="verdict <?= $fv ? 'ok' : 'alerte' ?>" id="verdict-fichier"><span class="icone"><?= $fv ? '✓' : '!' ?></span><div>
        <h2><?= $e($t($fv ? 'Fichier authentique et en vigueur' : 'Fichier authentique, mais plus en vigueur')) ?></h2>
        <?php $vF = (int)$fichier['version']; $tF = $e($q($fichier['titre'])); $mF = $e($fichier['matricule']); $dF = $e($date($fichier['emis_le'])); $sF = '<strong>' . $e($statutsCertif[$fichier['statut']] ?? $fichier['statut']) . '</strong>'; ?>
        <p><?= ['en' => "This file is exactly certificate no. $vF for the work $tF ($mF), issued on $dF. Status: $sF.", 'fr' => "Ce fichier est exactement le certificat n° $vF de l'œuvre $tF ($mF), émis le $dF. Statut : $sF.", 'es' => "Este archivo es exactamente el certificado n.º $vF de la obra $tF ($mF), emitido el $dF. Estado: $sF."][$L] ?></p>
      </div></div>
    <?php else: ?>
      <div class="verdict ko" id="verdict-fichier"><span class="icone">✕</span><div>
        <h2><?= $e($t('Fichier non reconnu')) ?></h2>
        <p><?= $e($t('Ce fichier ne correspond à aucun certificat émis par LIMART. Il a pu être modifié, même légèrement. Contactez LIMART avant toute transaction.')) ?></p>
      </div></div>
    <?php endif; ?>
  <?php endif; ?>

  <?php if ($resultat): [$classe, $icone, $titreEtat, $texteEtat] = $etats[$resultat['etat']]; ?>
    <div class="verdict <?= $classe ?>" id="verdict" data-etat="<?= $e($resultat['etat']) ?>"><span class="icone" aria-hidden="true"><?= $icone ?></span><div>
      <h2><?= $e($titreEtat) ?></h2>
      <p><?= $e($texteEtat) ?></p>
      <?php if (!empty($resultat['motif'])): ?><p class="motif"><?= $e($t('Motif :')) ?> <?= $e($resultat['motif']) ?></p><?php endif; ?>
    </div></div>
    <?php if (isset($resultat['titre'])): $r = $resultat; ?>
      <article class="fiche" id="fiche">
        <?php if ($r['photo']): ?><img src="<?= $e($r['photo']) ?>" alt="<?= $e($r['titre']) ?>, <?= $e($t('œuvre de Lima Bamba')) ?>"><?php endif; ?>
        <div>
          <span class="mat"><?= $e($r['matricule']) ?></span>
          <h3><?= $e($r['titre']) ?></h3>
          <div class="artiste">Lima Bamba</div>
          <dl>
            <div><dt><?= $e($t('Année et mois de finition')) ?></dt><dd><?= $e($moisAnnee((string)$r['finition'])) ?></dd></div>
            <div><dt><?= $e($t('Durée de réalisation')) ?></dt><dd><?= $e($duree((string)$r['duree'])) ?></dd></div>
            <div><dt><?= $e($t('Dimensions')) ?></dt><dd><?= $e($r['dimensions']) ?></dd></div>
            <div><dt><?= $e($t('Technique')) ?></dt><dd><?= $e($t((string)$r['technique'])) ?></dd></div>
            <?php if ($r['materiaux'] !== ''): ?><div><dt><?= $e($t('Matériaux')) ?></dt><dd><?= $e($r['materiaux']) ?></dd></div><?php endif; ?>
            <div><dt><?= $e($t('Inscription au registre')) ?></dt><dd><?= $e($date((string)$r['enregistrement'])) ?></dd></div>
            <div><dt><?= $e($t('Certificat')) ?></dt><dd><?php if ($r['certificat']): $vC = (int)$r['certificat']['version']; $dC = $e($date($r['certificat']['emis_le'])); $sC = $e($statutsCertif[$r['certificat']['statut']] ?? ''); ?><?= ['en' => "no. $vC, issued on $dC ($sC)", 'fr' => "n° $vC, émis le $dC ($sC)", 'es' => "n.º $vC, emitido el $dC ($sC)"][$L] ?><?php else: ?><?= $e($t('non émis')) ?><?php endif; ?></dd></div>
          </dl>
        </div>
      </article>
    <?php endif; ?>
  <?php endif; ?>

  <section class="pdf">
    <h2><?= $e($t('Vérifier un fichier de certificat')) ?></h2>
    <p><?= $e($t('Déposez le PDF reçu : s\'il a été modifié, même d\'un seul caractère, il ne sera pas reconnu. Le fichier n\'est pas conservé.')) ?></p>
    <form method="post" enctype="multipart/form-data">
      <input type="file" name="certificat" accept="application/pdf" required aria-label="<?= $e($t('Fichier PDF du certificat')) ?>">
      <button class="btn" type="submit"><?= $e($t('Vérifier le fichier')) ?></button>
    </form>
  </section>
</div></main>
<footer><div class="wrap"><?= $e($t('LIMART · Registre officiel des œuvres de Lima Bamba · Les informations des propriétaires et des collectionneurs ne sont jamais publiées.')) ?></div></footer>
</body>
</html>
