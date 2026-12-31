<?php
/* LIMART : page de partage d'une œuvre (lien envoyé sur WhatsApp).
   WhatsApp lit les balises « og: » pour afficher l'aperçu avec la photo du tableau ;
   un visiteur qui ouvre le lien est aussitôt conduit à l'œuvre sur la page du site. */
declare(strict_types=1);
require __DIR__ . '/noyau/commun.php';

header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=600');

/** Adresse publique du site (réglage « url_site », sinon l'adresse de la requête, nettoyée). */
function base_site(): string
{
    $fixe = trim((string)(config()['url_site'] ?? ''));
    if ($fixe !== '') return rtrim($fixe, '/') . '/';
    $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $hote = preg_replace('/[^a-zA-Z0-9.:\-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost')) ?: 'localhost';
    $dossier = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/oeuvre.php')), '/');
    return ($https ? 'https' : 'http') . '://' . $hote . $dossier . '/';
}

$base = base_site();
$L = langue_visiteur();
$suffixe = $L === 'en' ? '' : '?lang=' . $L;
$slug = (string)($_GET['id'] ?? '');
$o = null;
if (preg_match('/^[a-z0-9-]{1,80}$/', $slug)) {
    try {
        $q = db()->prepare("SELECT slug, titre, prix, texte, image, largeur, hauteur, vente FROM oeuvres WHERE slug = ? AND visible = 1 LIMIT 1");
        $q->execute([$slug]);
        $o = $q->fetch() ?: null;
    } catch (Throwable $e) {
        error_log('[LIMART] oeuvre.php : ' . $e->getMessage());
    }
}

if (!$o) {
    http_response_code(404);
    $cible = $base . $suffixe . '#collection';
    $titre = ['en' => 'LIMART Galerie · Works by Lima Bamba', 'fr' => 'LIMART Galerie · Œuvres de Lima Bamba', 'es' => 'LIMART Galerie · Obras de Lima Bamba'][$L];
    $desc = ['en' => 'Original paintings by Lima Bamba. Unique pieces.', 'fr' => 'Peintures originales de Lima Bamba. Pièces uniques.', 'es' => 'Pinturas originales de Lima Bamba. Piezas únicas.'][$L];
    $image = $base . 'img/dame-soul.jpg';
    $l = 1050; $hh = 1400;
} else {
    $cible = $base . $suffixe . '#' . $o['slug'];
    $titre = $o['titre'] . ' · Lima Bamba · LIMART Galerie';
    $etat = $o['vente'] === 'vendu' ? ['en' => 'Sold', 'fr' => 'Vendue', 'es' => 'Vendida'][$L] : ($o['prix'] ? $o['prix'] : ['en' => 'Price on request', 'fr' => 'Prix sur demande', 'es' => 'Precio a consultar'][$L]);
    // Le texte du tableau est écrit en français : il n'est repris que sur la version française.
    $desc = ['en' => 'Original painting by Lima Bamba · ', 'fr' => 'Peinture originale de Lima Bamba · ', 'es' => 'Pintura original de Lima Bamba · '][$L] . $etat . '.' . ($L === 'fr' ? ' ' . mb_strimwidth((string)$o['texte'], 0, 160, '…', 'UTF-8') : '');
    $image = $base . ltrim((string)$o['image'], '/');
    $l = (int)$o['largeur'] ?: 1050; $hh = (int)$o['hauteur'] ?: 1400;
}
?><!DOCTYPE html>
<html lang="<?= $L ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, follow">
<title><?= h($titre) ?></title>
<meta name="description" content="<?= h($desc) ?>">
<meta property="og:type" content="article">
<meta property="og:site_name" content="LIMART Galerie">
<meta property="og:title" content="<?= h($titre) ?>">
<meta property="og:description" content="<?= h($desc) ?>">
<meta property="og:url" content="<?= h($base . 'oeuvre.php' . ($o ? '?id=' . rawurlencode($o['slug']) . ($L === 'en' ? '' : '&lang=' . $L) : '')) ?>">
<meta property="og:image" content="<?= h($image) ?>">
<meta property="og:image:width" content="<?= $l ?>">
<meta property="og:image:height" content="<?= $hh ?>">
<meta property="og:locale" content="<?= ['en' => 'en_GB', 'fr' => 'fr_FR', 'es' => 'es_ES'][$L] ?>">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:image" content="<?= h($image) ?>">
<link rel="icon" href="<?= h($base) ?>favicon.ico" sizes="48x48">
<link rel="icon" type="image/png" sizes="192x192" href="<?= h($base) ?>img/favicon-192.png">
<link rel="apple-touch-icon" href="<?= h($base) ?>img/apple-touch-icon.png">
<meta http-equiv="refresh" content="0; url=<?= h($cible) ?>">
<style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#f5f4f0;color:#111110;font:300 15px/1.6 Inter,Arial,sans-serif;text-align:center}img{max-width:220px;height:auto;display:block;margin:0 auto 18px}a{color:#111110}</style>
</head>
<body>
<main>
  <img src="<?= h($image) ?>" alt="<?= h($o['titre'] ?? 'LIMART') ?>" width="<?= $l ?>" height="<?= $hh ?>">
  <p><a href="<?= h($cible) ?>"><?= $L === 'en' ? 'View ' . ($o ? '“' . h($o['titre']) . '”' : 'the collection') . ' on the LIMART website' : ($L === 'es' ? 'Ver ' . ($o ? '«' . h($o['titre']) . '»' : 'la colección') . ' en el sitio web de LIMART' : 'Voir ' . ($o ? '« ' . h($o['titre']) . ' »' : 'la collection') . ' sur le site LIMART') ?></a></p>
</main>
<script>location.replace(<?= json_encode($cible, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);</script>
</body>
</html>
