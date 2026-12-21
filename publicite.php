<?php
/* LIMART : publicité affichée sous le titre du site (texte, photo ou vidéo), lue par la page du site. */
declare(strict_types=1);
require __DIR__ . '/noyau/commun.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache');
header('X-Content-Type-Options: nosniff');

try {
    $p = db()->query('SELECT type, titre, texte, fichier, largeur, hauteur FROM publicite WHERE id = 1 AND actif = 1')->fetch();
    if (!$p) {
        echo json_encode(['actif' => false]);
        exit;
    }
    echo json_encode([
        'actif' => true,
        'type' => $p['type'],
        'titre' => $p['titre'],
        'texte' => $p['texte'],
        'media' => $p['type'] === 'texte' ? '' : $p['fichier'],
        'w' => (int)$p['largeur'],
        'h' => (int)$p['hauteur'],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    error_log('[LIMART] publicite.php : ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['actif' => false]);
}
