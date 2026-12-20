<?php
/* LIMART : pages du registre dans l'espace artiste (liste et fiche). Inclus par admin/index.php. */
if (!defined('LIMART_ADMIN')) { http_response_code(404); exit; }

$libellesHistorique = [
    'creation' => 'Création de la fiche',
    'modification' => 'Modification de la fiche',
    'immatriculation' => 'Validation et attribution du matricule',
    'certificat_emis' => 'Émission du certificat',
    'certificat_reedite' => 'Réédition du certificat',
    'certificat_revoque' => 'Révocation du certificat',
    'statut' => 'Changement de statut',
    'media_ajoute' => 'Photo ou vidéo ajoutée',
    'media_supprime' => 'Photo ou vidéo retirée',
    'provenance_declaree' => 'Transfert de propriété déclaré',
    'provenance_verifiee' => 'Changement de propriétaire vérifié',
    'provenance_rejetee' => 'Déclaration de transfert rejetée',
    'retrait_catalogue' => 'Retirée du catalogue public',
    'brouillon_supprime' => 'Brouillon supprimé',
];
$libellesChamps = [
    'titre' => 'Titre', 'description' => 'Description', 'technique' => 'Technique', 'materiaux' => 'Matériaux', 'dimensions' => 'Dimensions',
    'date_debut' => 'Début', 'date_finition' => 'Finition', 'duree_calculee' => 'Durée calculée', 'duree_mois' => 'Durée retenue',
    'duree_justification' => 'Justification de la durée', 'informations' => 'Informations complémentaires', 'photo' => 'Photographie principale', 'signature' => 'Signature',
];
$cite = fn($x): string => ($x === '' || $x === null) ? '(vide)' : '« ' . $x . ' »';
$detailHistorique = function (array $e) use ($libellesChamps, $cite): string {
    $d = json_decode((string)$e['detail'], true) ?: [];
    return match ($e['type']) {
        'modification' => implode(' · ', array_map(fn($c, $v) => ($libellesChamps[$c] ?? $c) . (is_array($v) ? ' : ' . $cite($v[0] ?? '') . ' → ' . $cite($v[1] ?? '') : ' : ' . $v), array_keys($d), $d)),
        'immatriculation' => 'Matricule ' . ($d['matricule'] ?? '') . ' · finition ' . ($d['finition'] ?? '') . ' · ' . ($d['duree_mois'] ?? '') . ' mois' . (!empty($d['justification']) ? ' (justification : ' . $d['justification'] . ')' : ''),
        'certificat_emis', 'certificat_reedite' => 'Version ' . ($d['version'] ?? '') . ' · empreinte ' . substr((string)($d['empreinte_pdf'] ?? ''), 0, 16) . '…' . (!empty($d['motif']) ? ' · motif : ' . $d['motif'] : ''),
        'certificat_revoque' => 'Version ' . ($d['version'] ?? '') . ' · motif : ' . ($d['motif'] ?? ''),
        'statut' => (REGISTRE_STATUTS[$d['avant'] ?? ''] ?? '') . ' → ' . (REGISTRE_STATUTS[$d['apres'] ?? ''] ?? '') . ' · motif : ' . ($d['motif'] ?? ''),
        'media_ajoute', 'media_supprime' => (($d['type'] ?? '') === 'video' ? 'Vidéo' : 'Photo') . (!empty($d['legende']) ? ' « ' . $d['legende'] . ' »' : ''),
        'provenance_declaree' => (PROVENANCE_TYPES[$d['type'] ?? ''] ?? '') . ' · déclaration n° ' . ($d['declaration'] ?? ''),
        'provenance_verifiee', 'provenance_rejetee' => 'Déclaration n° ' . ($d['declaration'] ?? '') . (!empty($d['motif']) ? ' · ' . $d['motif'] : ''),
        'creation' => ($d['origine'] ?? '') === 'catalogue' ? 'Fiche préparée depuis la collection du site' : 'Fiche créée dans le registre',
        default => '',
    };
};
$badgeStatut = fn(string $s) => '<span class="badge statut-' . h($s) . '">' . h(REGISTRE_STATUTS[$s] ?? $s) . '</span>';
$badgeCertif = fn(?string $s) => match ($s) {
    'valide' => '<span class="badge sec">Certificat en vigueur</span>',
    'remplace' => '<span class="badge">Certificat remplacé</span>',
    'revoque' => '<span class="badge statut-revoquee">Certificat révoqué</span>',
    default => '<span class="badge">Sans certificat</span>',
};
?>
<style>
.reg-entete{display:flex;justify-content:space-between;align-items:end;gap:16px;flex-wrap:wrap;margin-bottom:22px}
.reg-entete h1{font-size:40px}
.reg-entete p{margin:4px 0 0;color:var(--soft)}
.reg-stats{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:18px}
.reg-stats div{background:#fff;border:1px solid var(--line);padding:10px 16px;font-size:13px;color:var(--soft)}
.reg-stats strong{display:block;font:400 26px "Cormorant Garamond",serif;color:var(--ink)}
.integrite{padding:10px 14px;border:1px solid #b7d7b9;background:#eef7ef;font-size:13px;margin-bottom:18px}
.integrite.ko{border-color:#e2b4b5;background:#fbeeee;color:var(--rouge)}
.filtres{display:grid;grid-template-columns:minmax(0,2fr) repeat(4,minmax(0,1fr)) auto;gap:10px;align-items:end;background:#fff;border:1px solid var(--line);padding:14px 16px;margin-bottom:16px}
.filtres select,.filtres input{width:100%;font:400 14px Inter,sans-serif;border:1px solid #cfcfcf;padding:8px 10px;background:#fff;border-radius:0}
.filtres label{margin-bottom:4px;font-size:12px}
.reg-table{width:100%;border-collapse:collapse;background:#fff;border:1px solid var(--line)}
.reg-table th{font-size:12px;font-weight:500;color:var(--soft);text-align:left;padding:10px 12px;border-bottom:1px solid var(--line);text-transform:uppercase;letter-spacing:.04em}
.reg-table td{padding:10px 12px;border-bottom:1px solid var(--line);vertical-align:middle;font-size:14px}
.reg-table tr:last-child td{border-bottom:0}
.reg-table img{width:48px;height:60px;object-fit:cover;background:#eee;display:block}
.matricule{font:500 14px/1.2 Inter,monospace;letter-spacing:.04em;white-space:nowrap}
.matricule.grand{font-size:22px;padding:8px 14px;border:1px solid var(--ink);display:inline-block;background:#fff}
.badge.statut-brouillon{border-color:#e2c48a;background:#fdf6e7;color:#7a5a12}
.badge.statut-enregistree{border-color:#b7d7b9;background:#eef7ef;color:#275c2c}
.badge.statut-signalee{border-color:#e2c48a;background:#fff4e0;color:#8a4b00}
.badge.statut-revoquee{border-color:#e2b4b5;background:#fbeeee;color:var(--rouge)}
.section-reg{background:#fff;border:1px solid var(--line);padding:24px 26px;margin-bottom:18px}
.section-reg h2{font-size:28px;margin-bottom:6px}
.section-reg > p.aide{margin:0 0 16px;font-size:13px}
.fiche-tete{display:grid;grid-template-columns:200px minmax(0,1fr);gap:24px;align-items:start;margin-bottom:18px}
.fiche-tete img{width:200px;height:auto;border:1px solid var(--line);background:#fff}
.verrou{font-size:12px;color:var(--soft)}
.verrou::before{content:"🔒 "}
input[type=date],input[type=number],select.champ-select{width:100%;font:400 15px Inter,sans-serif;color:var(--ink);background:#fff;border:1px solid #cfcfcf;padding:10px 12px;border-radius:0}
input:disabled,textarea:disabled{background:#f4f4f4;color:#555}
.duree-calc{font-size:13px;margin-top:6px;color:var(--soft)}
.duree-calc strong{color:var(--ink)}
.certifs{width:100%;border-collapse:collapse;margin:8px 0 14px}
.certifs td,.certifs th{padding:8px 10px;border-bottom:1px solid var(--line);font-size:13px;text-align:left}
.certifs th{color:var(--soft);font-weight:500}
.empreinte{font:12px Consolas,monospace;word-break:break-all;color:var(--soft)}
.qr-bloc{display:flex;gap:16px;align-items:center;flex-wrap:wrap;margin:10px 0 16px;padding:12px;border:1px solid var(--line);background:#fafafa}
.qr-bloc svg{border:1px solid var(--line);flex:none}
.medias{display:grid;grid-template-columns:repeat(auto-fill,minmax(160px,1fr));gap:12px;margin-bottom:14px}
.medias figure{margin:0;border:1px solid var(--line);padding:8px;background:#fafafa}
.medias img,.medias video{width:100%;height:130px;object-fit:cover;display:block;background:#000}
.medias figcaption{font-size:12px;color:var(--soft);margin:6px 0}
.chrono{list-style:none;margin:0;padding:0;border-left:2px solid var(--line)}
.chrono li{position:relative;padding:0 0 14px 18px}
.chrono li::before{content:"";position:absolute;left:-6px;top:6px;width:10px;height:10px;border-radius:50%;background:var(--ink)}
.chrono time{font-size:12px;color:var(--soft)}
.chrono strong{display:block;font-weight:500}
.chrono span{font-size:13px;color:var(--soft);overflow-wrap:anywhere}
.ligne-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px 14px;align-items:end}
.ligne-form textarea{min-height:70px}
.prov td .actions{justify-content:flex-start}
@media(max-width:991.98px){.filtres{grid-template-columns:repeat(2,minmax(0,1fr))}.filtres .recherche{grid-column:1/-1}}
@media(max-width:767.98px){.fiche-tete{grid-template-columns:minmax(0,1fr)}.fiche-tete img{width:160px}.reg-table .col-opt{display:none}.matricule.grand{font-size:17px}.section-reg{padding:18px 16px}}
</style>

<?php if ($page === 'registre'): ?>
  <div class="reg-entete">
    <div><h1>Registre LIMART</h1>
    <p>Matricules officiels, certificats d'authenticité et historique de chaque œuvre de Lima Bamba.</p></div>
    <a class="btn noir" href="?page=registre_fiche">+ Enregistrer une œuvre</a>
  </div>
  <?php if (!empty($nbCrees)): ?><div class="flash"><?= (int)$nbCrees ?> œuvre<?= $nbCrees > 1 ? 's' : '' ?> de la collection <?= $nbCrees > 1 ? 'ont' : 'a' ?> reçu une fiche brouillon : complétez les dates puis validez pour attribuer le matricule.</div><?php endif; ?>
  <div class="reg-stats">
    <div><strong><?= (int)$totaux['immatriculees'] ?></strong>œuvres immatriculées</div>
    <div><strong><?= (int)$totaux['brouillons'] ?></strong>brouillons à valider</div>
    <div><strong><?= (int)$totaux['tout'] ?></strong>fiches au total</div>
  </div>
  <div class="integrite<?= $integrite['ok'] ? '' : ' ko' ?>" role="status">
    <?= $integrite['ok'] ? '✓ Registre intègre : ' . $integrite['nombre'] . ' événement' . ($integrite['nombre'] > 1 ? 's' : '') . ' d\'historique vérifié' . ($integrite['nombre'] > 1 ? 's' : '') . ' (chaîne d\'empreintes SHA-256).' : '⚠ Alerte d\'intégrité : ' . h($integrite['probleme']) ?>
  </div>

  <form class="filtres" method="get">
    <input type="hidden" name="page" value="registre">
    <div class="recherche"><label for="f-q">Rechercher (matricule ou titre)</label><input id="f-q" name="q" value="<?= h($filtres['q']) ?>" placeholder="LIM-2026-09-03-001"></div>
    <div><label for="f-annee">Année</label><select id="f-annee" name="annee"><option value="">Toutes</option><?php foreach ($valeursFiltres['annee'] as $a): ?><option <?= (int)$a === $filtres['annee'] ? 'selected' : '' ?>><?= (int)$a ?></option><?php endforeach; ?></select></div>
    <div><label for="f-mois">Mois</label><select id="f-mois" name="mois"><option value="">Tous</option><?php foreach (MOIS_FR as $n => $m): ?><option value="<?= $n ?>" <?= $n === $filtres['mois'] ? 'selected' : '' ?>><?= sprintf('%02d', $n) ?> · <?= $m ?></option><?php endforeach; ?></select></div>
    <div><label for="f-duree">Durée</label><select id="f-duree" name="duree"><option value="">Toutes</option><?php foreach ($valeursFiltres['duree'] as $d): ?><option value="<?= (int)$d ?>" <?= (int)$d === $filtres['duree'] ? 'selected' : '' ?>><?= (int)$d ?> mois</option><?php endforeach; ?></select></div>
    <div><label for="f-statut">Statut</label><select id="f-statut" name="statut"><option value="">Tous</option><?php foreach (REGISTRE_STATUTS as $k => $l): ?><option value="<?= $k ?>" <?= $k === $filtres['statut'] ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
    <div><button class="btn petit noir" type="submit">Filtrer</button> <a class="lien" href="?page=registre">Effacer</a></div>
  </form>

  <div style="overflow-x:auto">
  <table class="reg-table">
    <thead><tr><th></th><th>Matricule</th><th>Œuvre</th><th class="col-opt">Finition</th><th class="col-opt">Durée</th><th>Statut</th><th class="col-opt">Certificat</th><th></th></tr></thead>
    <tbody>
    <?php if (!$fiches): ?><tr><td colspan="8" class="vide">Aucune œuvre ne correspond.</td></tr><?php endif; ?>
    <?php foreach ($fiches as $r): ?>
      <tr>
        <td><?php if ($r['photo']): ?><img src="../<?= h($r['photo']) ?>" alt="" loading="lazy"><?php endif; ?></td>
        <td><?= $r['matricule'] ? '<span class="matricule">' . h($r['matricule']) . '</span>' : '<span class="aide">attribué à la validation</span>' ?></td>
        <td><strong><?= h($r['titre']) ?></strong></td>
        <td class="col-opt"><?= h(registre_mois_annee($r['mois'] ? (int)$r['mois'] : ($r['date_finition'] ? (int)substr($r['date_finition'], 5, 2) : null), $r['annee'] ? (int)$r['annee'] : ($r['date_finition'] ? (int)substr($r['date_finition'], 0, 4) : null))) ?: '—' ?></td>
        <td class="col-opt"><?= $r['duree_mois'] ? (int)$r['duree_mois'] . ' mois' : '—' ?></td>
        <td><?= $badgeStatut($r['statut']) ?></td>
        <td class="col-opt"><?= $r['matricule'] ? $badgeCertif($r['certif_statut']) . ($r['certif_version'] > 1 ? ' <span class="aide">v' . (int)$r['certif_version'] . '</span>' : '') : '' ?></td>
        <td><a class="btn petit" href="?page=registre_fiche&amp;id=<?= (int)$r['id'] ?>">Ouvrir</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>

  <section class="section-reg" id="signature" style="margin-top:22px">
    <h2>Signature de l'artiste</h2>
    <p class="aide">Elle figure sur chaque certificat. Image PNG (idéalement sur fond transparent) ou JPEG. Elle est conservée dans un dossier privé, jamais publié sur le site.</p>
    <?php if ($signatureGenerale): ?><p><img src="?page=registre_fichier&amp;type=signature&amp;id=0" alt="Signature actuelle" style="max-height:80px;max-width:280px;border:1px solid var(--line);background:#fff;padding:6px"></p><?php endif; ?>
    <form method="post" enctype="multipart/form-data" class="ligne-form">
      <input type="hidden" name="jeton" value="<?= $j ?>"><input type="hidden" name="action" value="registre_signature_generale">
      <div><label for="sig-g"><?= $signatureGenerale ? 'Remplacer la signature' : 'Fichier de signature' ?></label><input type="file" id="sig-g" name="signature" accept="image/png,image/jpeg" required></div>
      <div><button class="btn petit noir" type="submit">Enregistrer la signature</button></div>
    </form>
  </section>

<?php else: /* ---------- Fiche ---------- */ $f = $fiche; $v = $vr; ?>
  <div class="reg-entete">
    <div>
      <a href="?page=registre">← Registre</a>
      <h1><?= $f ? h($f['titre']) : 'Enregistrer une œuvre' ?></h1>
      <?php if ($f): ?><p><?= $badgeStatut($f['statut']) ?> <?php if ($f['statut_motif']): ?><span class="aide">Motif : <?= h($f['statut_motif']) ?></span><?php endif; ?></p><?php endif; ?>
    </div>
    <?php if ($verrouillee): ?>
      <div style="text-align:right"><div class="aide">Matricule officiel</div><span class="matricule grand" id="matricule-officiel"><?= h($f['matricule']) ?></span></div>
    <?php endif; ?>
  </div>
  <?php if ($erreurForm): ?><div class="flash err" role="alert"><?= h($erreurForm) ?></div><?php endif; ?>

  <?php if ($f && !$verrouillee): ?>
  <section class="section-reg" id="validation">
    <h2>Validation et matricule</h2>
    <?php
      $finPrev = $f['date_finition'] ? DateTimeImmutable::createFromFormat('!Y-m-d', $f['date_finition']) : null;
      $prefixe = $finPrev && $f['duree_mois'] ? sprintf('LIM-%s-%s-%02d-', $finPrev->format('Y'), $finPrev->format('m'), (int)$f['duree_mois']) : null;
    ?>
    <?php if ($manques): ?>
      <p class="aide">Pour valider, complétez : <strong><?= h(implode(', ', $manques)) ?></strong>.</p>
    <?php else: ?>
      <p>Matricule prévu : <span class="matricule"><?= h($prefixe) ?>···</span> <span class="aide">(le numéro chronologique est attribué à la validation)</span></p>
      <form method="post" onsubmit="return confirm('Valider « <?= h(addslashes($f['titre'])) ?> » ?\n\nLe matricule sera attribué définitivement. Les dates et la durée ne pourront plus être modifiées.')">
        <input type="hidden" name="jeton" value="<?= $j ?>"><input type="hidden" name="registre_id" value="<?= (int)$f['id'] ?>">
        <button class="btn noir" name="action" value="registre_valider">Valider et attribuer le matricule</button>
      </form>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <form class="section-reg" method="post" enctype="multipart/form-data" id="form-fiche">
    <h2>Fiche de l'œuvre</h2>
    <p class="aide"><?= $verrouillee ? 'Les dates et la durée composent le matricule : elles sont verrouillées. Les autres informations restent corrigibles ; chaque modification est inscrite à l\'historique.' : 'Les champs marqués * sont nécessaires pour la validation.' ?>
      <?php if ($f && $lienCatalogue): ?> · Œuvre présente dans la collection du site<?= $lienCatalogue['visible'] ? '' : ' (masquée)' ?>.<?php elseif ($f && $f['oeuvre_id'] === null): ?> · Œuvre hors de la collection du site.<?php endif; ?></p>
    <input type="hidden" name="jeton" value="<?= $j ?>"><input type="hidden" name="action" value="registre_enregistrer"><input type="hidden" name="registre_id" value="<?= (int)($f['id'] ?? 0) ?>">
    <div class="fiche-tete">
      <div><?php if (!empty($v['photo'])): ?><img src="../<?= h($v['photo']) ?>" alt="Photographie principale"><?php else: ?><div class="aide">Pas encore de photographie.</div><?php endif; ?></div>
      <div>
        <label for="photo">Photographie principale<?= $f ? ' (laisser vide pour la garder)' : ' *' ?></label>
        <input type="file" id="photo" name="photo" accept="image/jpeg,image/png,image/webp" <?= $f ? '' : 'required' ?>>
        <div class="aide">JPEG, PNG ou WebP, 20 Mo au maximum. Elle figure sur le certificat et la page de vérification.</div>
      </div>
    </div>
    <div class="grille">
      <div class="full"><label for="r-titre">Titre de l'œuvre *</label><input type="text" id="r-titre" name="titre" maxlength="160" required value="<?= h($v['titre']) ?>"></div>
      <div><label for="r-technique">Technique *</label><input type="text" id="r-technique" name="technique" maxlength="120" value="<?= h($v['technique']) ?>"></div>
      <div><label for="r-materiaux">Matériaux</label><input type="text" id="r-materiaux" name="materiaux" maxlength="255" placeholder="ex. acrylique, feuille d'or, toile de lin" value="<?= h($v['materiaux']) ?>"></div>
      <div><label for="r-dimensions">Dimensions *</label><input type="text" id="r-dimensions" name="dimensions" maxlength="80" placeholder="60 × 60 cm" value="<?= h($v['dimensions']) ?>"></div>
      <div><label>Date d'enregistrement au registre</label><input type="text" disabled value="<?= $f && $f['date_enregistrement'] ? h(date('d/m/Y', strtotime($f['date_enregistrement']))) : 'Attribuée automatiquement à la validation' ?>"></div>
      <div><label for="r-debut">Date de début de réalisation</label><input type="date" id="r-debut" name="date_debut" value="<?= h((string)($v['date_debut'] ?? '')) ?>" <?= $verrouillee ? 'disabled' : '' ?> max="<?= date('Y-m-d') ?>"></div>
      <div><label for="r-fin">Date de finition *</label><input type="date" id="r-fin" name="date_finition" value="<?= h((string)($v['date_finition'] ?? '')) ?>" <?= $verrouillee ? 'disabled' : '' ?> max="<?= date('Y-m-d') ?>"></div>
      <div>
        <label for="r-duree">Durée de réalisation retenue (mois) *</label>
        <input type="number" id="r-duree" name="duree_mois" min="1" max="99" step="1" value="<?= h((string)($v['duree_mois'] ?? '')) ?>" <?= $verrouillee ? 'disabled' : '' ?>>
        <div class="duree-calc" id="duree-calc"></div>
      </div>
      <div id="zone-justif"><label for="r-justif">Justification de la durée (si elle diffère du calcul)</label><input type="text" id="r-justif" name="duree_justification" maxlength="255" placeholder="ex. interruption de 2 mois pour exposition" value="<?= h((string)($v['duree_justification'] ?? '')) ?>" <?= $verrouillee ? 'disabled' : '' ?>></div>
      <?php if ($verrouillee): ?><div class="full verrou">Dates et durée verrouillées par le matricule <?= h($f['matricule']) ?> (validé le <?= h(date('d/m/Y à H:i', strtotime($f['valide_le']))) ?>).</div><?php endif; ?>
      <div class="full"><label for="r-desc">Description artistique</label><textarea id="r-desc" name="description" maxlength="8000"><?= h($v['description']) ?></textarea></div>
      <div class="full"><label for="r-infos">Informations complémentaires <span class="aide">(visibles uniquement par vous)</span></label><textarea id="r-infos" name="informations" maxlength="8000" style="min-height:90px"><?= h($v['informations']) ?></textarea></div>
      <div class="full">
        <label for="r-sig">Signature propre à cette œuvre <span class="aide">(facultatif : sinon, la signature générale de l'artiste est utilisée)</span></label>
        <?php if (!empty($f['signature'])): ?><img src="?page=registre_fichier&amp;type=signature&amp;id=<?= (int)$f['id'] ?>" alt="Signature de la fiche" style="max-height:60px;border:1px solid var(--line);background:#fff;padding:4px;margin-bottom:6px;display:block"><?php endif; ?>
        <input type="file" id="r-sig" name="signature" accept="image/png,image/jpeg">
      </div>
    </div>
    <div class="boutons"><button class="btn noir" type="submit"><?= $f ? 'Enregistrer les modifications' : 'Créer la fiche (brouillon)' ?></button></div>
  </form>
  <script>
  (() => {
    const d = document.getElementById('r-debut'), fi = document.getElementById('r-fin'), du = document.getElementById('r-duree'), out = document.getElementById('duree-calc'), zj = document.getElementById('zone-justif');
    if (!d || d.disabled) return;
    function calc() {
      if (!d.value || !fi.value) return null;
      const j = (new Date(fi.value) - new Date(d.value)) / 864e5;
      return j < 0 ? -1 : Math.max(1, Math.round(j / 30.436875));
    }
    function maj() {
      const c = calc();
      if (c === -1) { out.innerHTML = '<span style="color:#a4161a">La date de début doit précéder la finition.</span>'; return; }
      if (c === null) { out.textContent = 'Renseignez le début et la finition pour calculer la durée automatiquement.'; zj.style.opacity = 1; return; }
      out.innerHTML = 'Durée calculée : <strong>' + c + ' mois</strong> (jours ÷ 30,44, arrondi).';
      if (du.dataset.touche !== '1' || !du.value) du.value = c;
      zj.style.opacity = String(du.value) === String(c) ? .45 : 1;
    }
    du.addEventListener('input', () => { du.dataset.touche = '1'; maj(); });
    d.addEventListener('change', maj); fi.addEventListener('change', maj);
    if (du.value) du.dataset.touche = '1';
    maj();
  })();
  </script>

  <?php if ($f && $verrouillee): ?>
  <section class="section-reg" id="certificat">
    <h2>Certificat d'authenticité</h2>
    <p class="aide">PDF signé par l'artiste, avec QR code de vérification. Une réédition garde le même matricule ; l'ancienne version est alors marquée « remplacée ».</p>
    <?php if (!$outilsCertificat): ?><div class="flash err">Les outils de certificat (PDF et QR code) ne sont pas encore installés sur le serveur.</div><?php endif; ?>
    <?php if (!$signatureFiche): ?><div class="flash err">Aucune signature : ajoutez la signature de l'artiste dans <a href="?page=registre#signature">Registre › Signature de l'artiste</a>.</div><?php endif; ?>
    <?php if ($qrApercu): ?>
      <div class="qr-bloc"><?= $qrApercu ?><div><div class="aide">QR code de vérification</div><a href="<?= h($urlVerif) ?>" target="_blank" rel="noopener" id="lien-verification"><?= h($urlVerif) ?></a></div></div>
    <?php endif; ?>
    <?php if ($certificats): ?>
      <div style="overflow-x:auto"><table class="certifs">
        <thead><tr><th>Version</th><th>Émis le</th><th>Statut</th><th>Empreinte du fichier (SHA-256)</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($certificats as $c): ?>
          <tr class="certif-<?= h($c['statut']) ?>">
            <td>v<?= (int)$c['version'] ?></td>
            <td><?= h(date('d/m/Y H:i', strtotime($c['emis_le']))) ?></td>
            <td><?= $badgeCertif($c['statut']) ?><?php if ($c['motif']): ?><div class="aide"><?= h($c['motif']) ?></div><?php endif; ?></td>
            <td class="empreinte"><?= h($c['empreinte']) ?></td>
            <td><a class="btn petit" href="?page=registre_fichier&amp;type=certificat&amp;id=<?= (int)$c['id'] ?>">Télécharger</a> <a class="lien" href="?page=registre_fichier&amp;type=certificat&amp;id=<?= (int)$c['id'] ?>&amp;voir=1" target="_blank" rel="noopener">Voir</a></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
    <?php $enVigueur = array_values(array_filter($certificats, fn($c) => $c['statut'] === 'valide'))[0] ?? null; ?>
    <?php if ($f['statut'] === 'enregistree'): ?>
      <form method="post" class="ligne-form" style="margin-bottom:12px">
        <input type="hidden" name="jeton" value="<?= $j ?>"><input type="hidden" name="registre_id" value="<?= (int)$f['id'] ?>">
        <?php if ($certificats): ?><div><label for="motif-reed">Motif de la réédition *</label><input type="text" id="motif-reed" name="motif" maxlength="255" required placeholder="ex. correction des matériaux, certificat perdu"></div><?php endif; ?>
        <div><button class="btn noir" name="action" value="registre_certificat" <?= !$outilsCertificat || !$signatureFiche ? 'disabled' : '' ?>><?= $certificats ? 'Rééditer le certificat' : 'Émettre le certificat' ?></button></div>
      </form>
    <?php else: ?><p class="aide">Œuvre <?= h(mb_strtolower(REGISTRE_STATUTS[$f['statut']])) ?> : aucun nouveau certificat ne peut être émis.</p><?php endif; ?>
    <?php if ($enVigueur): ?>
      <form method="post" class="ligne-form" onsubmit="return confirm('Révoquer le certificat v<?= (int)$enVigueur['version'] ?> ? La page publique de vérification indiquera qu\'il n\'est plus valide.')">
        <input type="hidden" name="jeton" value="<?= $j ?>"><input type="hidden" name="registre_id" value="<?= (int)$f['id'] ?>"><input type="hidden" name="certificat_id" value="<?= (int)$enVigueur['id'] ?>">
        <div><label for="motif-rev">Motif de la révocation *</label><input type="text" id="motif-rev" name="motif" maxlength="255" required></div>
        <div><button class="btn petit danger" name="action" value="registre_certificat_revoquer">Révoquer le certificat v<?= (int)$enVigueur['version'] ?></button></div>
      </form>
    <?php endif; ?>
  </section>

  <section class="section-reg" id="statut">
    <h2>Statut de l'œuvre</h2>
    <p class="aide">« Signalée » : œuvre déclarée volée, perdue ou contestée. « Révoquée » : inscription annulée. Le statut et son motif s'affichent sur la page publique de vérification.</p>
    <form method="post" class="ligne-form">
      <input type="hidden" name="jeton" value="<?= $j ?>"><input type="hidden" name="registre_id" value="<?= (int)$f['id'] ?>">
      <div><label for="n-statut">Nouveau statut</label><select class="champ-select" id="n-statut" name="statut"><?php foreach (['enregistree', 'signalee', 'revoquee'] as $s): if ($s === $f['statut']) continue; ?><option value="<?= $s ?>"><?= REGISTRE_STATUTS[$s] ?><?= $s === 'enregistree' ? ' (rétablir)' : '' ?></option><?php endforeach; ?></select></div>
      <div><label for="m-statut">Motif *</label><input type="text" id="m-statut" name="motif" maxlength="255" required></div>
      <div><button class="btn petit" name="action" value="registre_statut">Changer le statut</button></div>
    </form>
  </section>

  <section class="section-reg" id="provenance">
    <h2>Provenance <span class="badge">Privé</span></h2>
    <p class="aide">Ventes et changements de propriétaire. Une déclaration ne compte qu'après votre vérification. Rien de cette section n'est jamais publié.</p>
    <?php if ($provenance): ?>
      <div style="overflow-x:auto"><table class="certifs prov">
        <thead><tr><th>Date</th><th>Type</th><th>Propriétaire</th><th>Contact</th><th>Prix</th><th>État</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($provenance as $p): ?>
          <tr>
            <td><?= $p['date_evenement'] ? h(date('d/m/Y', strtotime($p['date_evenement']))) : '—' ?></td>
            <td><?= h(PROVENANCE_TYPES[$p['type']] ?? $p['type']) ?></td>
            <td><strong><?= h($p['acquereur']) ?></strong><?php if ($p['note']): ?><div class="aide"><?= h($p['note']) ?></div><?php endif; ?></td>
            <td><?= h($p['contact']) ?></td>
            <td><?= h($p['prix']) ?></td>
            <td><?= match ($p['statut']) { 'verifiee' => '<span class="badge sec">Vérifiée</span>', 'rejetee' => '<span class="badge statut-revoquee">Rejetée</span>', default => '<span class="badge statut-brouillon">À vérifier</span>' } ?><?php if ($p['motif']): ?><div class="aide"><?= h($p['motif']) ?></div><?php endif; ?></td>
            <td><?php if ($p['statut'] === 'declaree'): ?>
              <form method="post" class="actions"><input type="hidden" name="jeton" value="<?= $j ?>"><input type="hidden" name="registre_id" value="<?= (int)$f['id'] ?>"><input type="hidden" name="provenance_id" value="<?= (int)$p['id'] ?>"><input type="hidden" name="action" value="registre_provenance_traiter">
                <input type="text" name="motif" maxlength="255" placeholder="Pièce justificative / motif" style="max-width:190px;padding:6px 8px;font-size:13px">
                <button class="btn petit noir" name="decision" value="verifiee">Vérifiée</button>
                <button class="btn petit danger" name="decision" value="rejetee">Rejeter</button>
              </form>
            <?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
    <details <?= $provenance ? '' : 'open' ?>>
      <summary style="cursor:pointer;margin:8px 0">Déclarer une vente ou un changement de propriétaire</summary>
      <form method="post" class="ligne-form" style="margin-top:10px">
        <input type="hidden" name="jeton" value="<?= $j ?>"><input type="hidden" name="registre_id" value="<?= (int)$f['id'] ?>"><input type="hidden" name="action" value="registre_provenance">
        <div><label for="p-type">Type</label><select class="champ-select" id="p-type" name="type"><?php foreach (PROVENANCE_TYPES as $k => $l): ?><option value="<?= $k ?>"><?= $l ?></option><?php endforeach; ?></select></div>
        <div><label for="p-date">Date du transfert</label><input type="date" id="p-date" name="date_evenement" max="<?= date('Y-m-d') ?>"></div>
        <div><label for="p-acq">Nouveau propriétaire *</label><input type="text" id="p-acq" name="acquereur" maxlength="160" required></div>
        <div><label for="p-contact">Contact</label><input type="text" id="p-contact" name="contact" maxlength="255"></div>
        <div><label for="p-prix">Prix</label><input type="text" id="p-prix" name="prix" maxlength="60"></div>
        <div style="grid-column:1/-1"><label for="p-note">Note (pièces justificatives, facture…)</label><textarea id="p-note" name="note" maxlength="4000"></textarea></div>
        <div><button class="btn petit noir" type="submit">Enregistrer la déclaration</button></div>
      </form>
    </details>
  </section>
  <?php endif; ?>

  <?php if ($f): ?>
  <section class="section-reg" id="medias">
    <h2>Photographies et vidéos complémentaires</h2>
    <p class="aide">Détails, revers, signature au dos, atelier, vidéo de l'œuvre… Conservés dans la fiche.</p>
    <?php if ($medias): ?><div class="medias">
      <?php foreach ($medias as $m): ?>
        <figure>
          <?php if ($m['type'] === 'video'): ?><video src="../<?= h($m['fichier']) ?>" controls muted playsinline preload="metadata"></video><?php else: ?><img src="../<?= h($m['fichier']) ?>" alt="<?= h($m['legende']) ?>" loading="lazy"><?php endif; ?>
          <figcaption><?= h($m['legende'] ?: ($m['type'] === 'video' ? 'Vidéo' : 'Photo')) ?></figcaption>
          <form method="post" onsubmit="return confirm('Retirer ce fichier de la fiche ?')"><input type="hidden" name="jeton" value="<?= $j ?>"><input type="hidden" name="registre_id" value="<?= (int)$f['id'] ?>"><input type="hidden" name="media_id" value="<?= (int)$m['id'] ?>"><button class="lien" name="action" value="registre_media_supprimer">Retirer</button></form>
        </figure>
      <?php endforeach; ?>
    </div><?php endif; ?>
    <form method="post" enctype="multipart/form-data" class="ligne-form">
      <input type="hidden" name="jeton" value="<?= $j ?>"><input type="hidden" name="registre_id" value="<?= (int)$f['id'] ?>"><input type="hidden" name="action" value="registre_media_ajouter">
      <div><label for="m-type">Type</label><select class="champ-select" id="m-type" name="type"><option value="photo">Photographie</option><option value="video">Vidéo</option></select></div>
      <div><label for="m-fichier">Fichier</label><input type="file" id="m-fichier" name="media" accept="image/jpeg,image/png,image/webp,video/mp4,video/webm,video/quicktime,.mov" required></div>
      <div><label for="m-leg">Légende</label><input type="text" id="m-leg" name="legende" maxlength="160" placeholder="ex. détail du coin inférieur"></div>
      <div><button class="btn petit noir" type="submit">Ajouter</button></div>
    </form>
  </section>

  <section class="section-reg" id="historique">
    <h2>Historique</h2>
    <p class="aide">Chaque événement est horodaté et chaîné par empreinte : il ne peut être ni modifié ni effacé sans que le registre le détecte.</p>
    <ol class="chrono">
      <?php foreach ($historique as $e): ?>
        <li><time datetime="<?= h(date('c', strtotime($e['quand']))) ?>"><?= h(date('d/m/Y à H:i:s', strtotime($e['quand']))) ?></time><strong><?= h($libellesHistorique[$e['type']] ?? $e['type']) ?></strong><span><?= h($detailHistorique($e)) ?></span><span> · <?= h($e['auteur']) ?></span></li>
      <?php endforeach; ?>
    </ol>
  </section>

  <?php if (!$verrouillee): ?>
  <form method="post" onsubmit="return confirm('Supprimer définitivement ce brouillon ?')" style="margin-top:8px">
    <input type="hidden" name="jeton" value="<?= $j ?>"><input type="hidden" name="registre_id" value="<?= (int)$f['id'] ?>">
    <button class="btn petit danger" name="action" value="registre_supprimer_brouillon">Supprimer ce brouillon</button>
    <span class="aide">Possible uniquement avant la validation.</span>
  </form>
  <?php endif; ?>
  <?php endif; ?>
<?php endif; ?>
