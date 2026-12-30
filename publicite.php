<?php
/* LIMART : affiche (publicité) lue par la page du site :
   - la publicité principale (texte, photo ou vidéo), si elle est affichée ;
   - les photos de l'affiche, chacune avec son titre et sa description (agrandies au clic). */
declare(strict_types=1);
require __DIR__ . '/noyau/commun.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache');
header('X-Content-Type-Options: nosniff');

try {
    $db = db();
    $p = $db->query('SELECT type, titre, texte, fichier, largeur, hauteur FROM publicite WHERE id = 1 AND actif = 1')->fetch();
    $photos = array_map(fn($m) => [
        'type' => in_array($m['type'], ['photo', 'video', 'texte'], true) ? $m['type'] : 'photo',
        'src' => $m['type'] === 'texte' ? '' : $m['fichier'],
        'titre' => $m['titre'],
        'texte' => $m['description'],
        'w' => (int)$m['largeur'],
        'h' => (int)$m['hauteur'],
    ], $db->query('SELECT type, fichier, titre, description, largeur, hauteur FROM publicite_photos ORDER BY ordre, id')->fetchAll());

    if (!$p && !$photos) {
        echo json_encode(['actif' => false]);
        exit;
    }
    $r = $p ? [
        'actif' => true,
        'type' => $p['type'],
        'titre' => $p['titre'],
        'texte' => $p['texte'],
        'media' => $p['type'] === 'texte' ? '' : $p['fichier'],
        'w' => (int)$p['largeur'],
        'h' => (int)$p['hauteur'],
    ] : ['actif' => false];
    $r['photos'] = $photos;
    echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    error_log('[LIMART] publicite.php : ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['actif' => false]);
}
