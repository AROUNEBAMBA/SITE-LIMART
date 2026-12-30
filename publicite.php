<?php
/* LIMART : affiche (publicité) lue par la page du site :
   - la publicité principale (photo, vidéo, texte et lien, ensemble ou non), si elle est affichée ;
   - les éléments de l'affiche, chacun avec sa photo, sa vidéo, son titre, sa description et son lien. */
declare(strict_types=1);
require __DIR__ . '/noyau/commun.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache');
header('X-Content-Type-Options: nosniff');

try {
    $db = db();
    $p = $db->query('SELECT titre, texte, fichier, video, lien, largeur, hauteur FROM publicite WHERE id = 1 AND actif = 1')->fetch();
    $photos = array_map(fn($m) => [
        'photo' => $m['fichier'],
        'video' => $m['video'],
        'titre' => $m['titre'],
        'texte' => $m['description'],
        'lien' => $m['lien'],
        'w' => (int)$m['largeur'],
        'h' => (int)$m['hauteur'],
    ], $db->query('SELECT fichier, video, lien, titre, description, largeur, hauteur FROM publicite_photos ORDER BY ordre, id')->fetchAll());

    if (!$p && !$photos) {
        echo json_encode(['actif' => false]);
        exit;
    }
    $r = $p ? [
        'actif' => true,
        'titre' => $p['titre'],
        'texte' => $p['texte'],
        'photo' => $p['fichier'],
        'video' => $p['video'],
        'lien' => $p['lien'],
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
