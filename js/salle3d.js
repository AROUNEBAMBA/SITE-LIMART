/* LIMART : salle d'exposition en 3D (bibliothèque libre Three.js, licence MIT, dans js/).
   Une salle à pans coupés : chaque tableau de la collection a son mur, sa lumière et son cartel.
   Le visiteur tourne la tête en glissant (souris ou doigt), avance vers un tableau d'un clic,
   passe au suivant avec les flèches, et ouvre la fiche de l'œuvre (prix, acquisition, WhatsApp). */
import * as THREE from './three.module.js';

const calme = matchMedia('(prefers-reduced-motion: reduce)');
const HAUT_MUR = 4.2, OEIL = 1.6, LARGEUR_MUR = 4.4;

export function creerSalle(conteneur, { oeuvres, photo, ouvrirFiche, auChangement, textes = {} }) {
  let rendu;
  try {
    rendu = new THREE.WebGLRenderer({ antialias: true, powerPreference: 'high-performance' });
  } catch (e) {
    return null; // pas de 3D sur cet appareil : la page affiche un message à la place.
  }
  rendu.setPixelRatio(Math.min(devicePixelRatio || 1, 2));
  rendu.toneMapping = THREE.ACESFilmicToneMapping;
  rendu.toneMappingExposure = 1.05;
  rendu.domElement.className = 'salle-canvas';
  rendu.domElement.setAttribute('aria-label', textes.aria || 'Salle d\'exposition en 3D : glissez pour regarder autour, cliquez sur un tableau pour vous approcher');
  rendu.domElement.setAttribute('role', 'img');
  conteneur.append(rendu.domElement);

  const scene = new THREE.Scene();
  scene.background = new THREE.Color(0x1a1816);
  scene.fog = new THREE.Fog(0x1a1816, 9, 22);
  const camera = new THREE.PerspectiveCamera(62, 1, 0.05, 60);
  camera.rotation.order = 'YXZ';
  camera.position.set(0, OEIL, 0);

  const n = Math.max(oeuvres.length, 1), cotes = Math.max(6, n);
  const R = LARGEUR_MUR / 2 / Math.sin(Math.PI / cotes); // rayon de la salle
  const apo = R * Math.cos(Math.PI / cotes);            // distance du centre à chaque mur
  const angle = (i) => (i / cotes) * Math.PI * 2;
  const devant = (t, d) => new THREE.Vector3(Math.sin(t) * d, 0, -Math.cos(t) * d);

  // Lumière douce de galerie, puis une lumière par tableau.
  scene.add(new THREE.HemisphereLight(0xfff6ea, 0x2a2320, 0.9));
  const plafonnier = new THREE.PointLight(0xfff1dc, 18, 0, 2);
  plafonnier.position.set(0, HAUT_MUR - 0.4, 0);
  scene.add(plafonnier);

  // Sol en parquet sombre (dessiné ici, sans fichier image), murs blancs cassés, plafond.
  const parquet = (() => {
    const c = document.createElement('canvas'); c.width = c.height = 512;
    const g = c.getContext('2d');
    for (let y = 0; y < 512; y += 32) {
      for (let x = (y / 32) % 2 ? -128 : 0; x < 512; x += 256) {
        const l = 22 + Math.random() * 10;
        g.fillStyle = `hsl(24 22% ${l}%)`; g.fillRect(x, y, 256, 32);
        g.fillStyle = 'rgba(0,0,0,.35)'; g.fillRect(x, y, 2, 32); g.fillRect(x, y + 31, 256, 1);
        for (let k = 0; k < 6; k++) { g.fillStyle = `rgba(0,0,0,${Math.random() * .08})`; g.fillRect(x, y + Math.random() * 30, 256, 1); }
      }
    }
    const t = new THREE.CanvasTexture(c); t.colorSpace = THREE.SRGBColorSpace;
    t.wrapS = t.wrapT = THREE.RepeatWrapping; t.repeat.set(R / 2, R / 2); t.anisotropy = 8;
    return t;
  })();
  const sol = new THREE.Mesh(new THREE.CircleGeometry(R, cotes, Math.PI / 2 - Math.PI / cotes), new THREE.MeshStandardMaterial({ map: parquet, roughness: 0.55, metalness: 0.05 }));
  sol.rotation.x = -Math.PI / 2;
  scene.add(sol);
  const plafond = new THREE.Mesh(new THREE.CircleGeometry(R, cotes, Math.PI / 2 - Math.PI / cotes), new THREE.MeshStandardMaterial({ color: 0xf4f1ec, roughness: 1, side: THREE.DoubleSide }));
  plafond.rotation.x = -Math.PI / 2; plafond.position.y = HAUT_MUR;
  scene.add(plafond);
  const anneau = new THREE.Mesh(new THREE.TorusGeometry(1.1, 0.03, 12, 90), new THREE.MeshBasicMaterial({ color: 0xfff4e0 }));
  anneau.rotation.x = Math.PI / 2; anneau.position.y = HAUT_MUR - 0.02;
  scene.add(anneau);

  const matMur = new THREE.MeshStandardMaterial({ color: 0xf1ece4, roughness: 0.95 });
  const matPlinthe = new THREE.MeshStandardMaterial({ color: 0x1d1b19, roughness: 0.7 });
  for (let i = 0; i < cotes; i++) {
    const t = angle(i), p = devant(t, apo);
    const mur = new THREE.Mesh(new THREE.PlaneGeometry(LARGEUR_MUR + 0.02, HAUT_MUR), matMur);
    mur.position.set(p.x, HAUT_MUR / 2, p.z); mur.rotation.y = -t;
    scene.add(mur);
    const plinthe = new THREE.Mesh(new THREE.BoxGeometry(LARGEUR_MUR, 0.12, 0.03), matPlinthe);
    plinthe.position.set(p.x * 0.995, 0.06, p.z * 0.995); plinthe.rotation.y = -t;
    scene.add(plinthe);
  }

  // Les tableaux : toile sur châssis, lumière dédiée, cartel à droite.
  const chargeur = new THREE.TextureLoader();
  const tableaux = [];
  const matChassis = new THREE.MeshStandardMaterial({ color: 0x141312, roughness: 0.6 });
  oeuvres.forEach((o, i) => {
    const t = angle(i), ratio = (o.w && o.h) ? o.w / o.h : 0.75;
    const h = ratio >= 1 ? 1.5 : 1.7, w = Math.min(h * ratio, 2.4);
    const groupe = new THREE.Group();
    const pos = devant(t, apo - 0.05);
    groupe.position.set(pos.x, OEIL + 0.05, pos.z); groupe.rotation.y = -t;
    const chassis = new THREE.Mesh(new THREE.BoxGeometry(w + 0.04, h + 0.04, 0.05), matChassis);
    groupe.add(chassis);
    const matToile = new THREE.MeshStandardMaterial({ color: 0x2a2826, roughness: 0.7 });
    const toile = new THREE.Mesh(new THREE.PlaneGeometry(w, h), matToile);
    toile.position.z = 0.0265; toile.userData.i = i;
    groupe.add(toile);
    chargeur.load(photo(o), (tex) => {
      tex.colorSpace = THREE.SRGBColorSpace; tex.anisotropy = rendu.capabilities.getMaxAnisotropy();
      matToile.map = tex; matToile.color.set(0xffffff); matToile.needsUpdate = true;
    });
    // Cartel : titre, dimensions et prix, comme dans une vraie galerie.
    const c = document.createElement('canvas'); c.width = 512; c.height = 300;
    const g = c.getContext('2d');
    g.fillStyle = '#fbfaf7'; g.fillRect(0, 0, 512, 300);
    g.fillStyle = '#111'; g.font = 'italic 500 46px "Cormorant Garamond", Georgia, serif';
    const titre = o.t.length > 22 ? o.t.slice(0, 21) + '…' : o.t;
    g.fillText(titre, 34, 82);
    g.fillStyle = '#6d6a64'; g.font = '26px Inter, Arial, sans-serif';
    g.fillText('Lima Bamba' + (o.d ? ' · ' + o.d : ''), 34, 132);
    g.fillText(textes.technique ? textes.technique(o) : (o.tech || 'Peinture sur toile'), 34, 170);
    g.fillStyle = '#111'; g.font = '500 30px Inter, Arial, sans-serif';
    g.fillText(textes.prix ? textes.prix(o) : (o.p || ''), 34, 240);
    if (o.v === 'vendu') { g.fillStyle = '#a3171d'; g.beginPath(); g.arc(352, 230, 8, 0, 7); g.fill(); g.font = '600 22px Inter, Arial, sans-serif'; g.fillText(textes.vendu || 'VENDU', 370, 238); }
    const texCartel = new THREE.CanvasTexture(c); texCartel.colorSpace = THREE.SRGBColorSpace;
    const cartel = new THREE.Mesh(new THREE.PlaneGeometry(0.36, 0.21), new THREE.MeshStandardMaterial({ map: texCartel, roughness: 0.9 }));
    cartel.position.set(w / 2 + 0.38, -0.55, 0.01);
    groupe.add(cartel);
    // Lumière dédiée au tableau.
    const spot = new THREE.SpotLight(0xfff0dd, 40, 0, 0.42, 0.55, 2);
    const ps = devant(t, apo - 1.6);
    spot.position.set(ps.x, HAUT_MUR - 0.1, ps.z);
    spot.target = toile;
    scene.add(spot);
    scene.add(groupe);
    tableaux.push({ toile, t, o, i, w, h });
  });

  // Position et regard : on glisse doucement vers la cible (vue d'ensemble ou devant un tableau).
  const cible = { pos: new THREE.Vector3(0, OEIL, 0), lacet: 0, tangage: 0, fov: 62 };
  let lacet = 0, tangage = 0, actuel = -1, inactif = 0, dernier = performance.now(), boucle = 0, ouvert = false;
  const regarder = (i) => -angle(i);
  function aller(i, approche = true) {
    if (!tableaux.length) return;
    const k = ((i % tableaux.length) + tableaux.length) % tableaux.length;
    actuel = k;
    const t = tableaux[k].t;
    // Lacet le plus proche (on ne fait pas un tour complet pour aller au voisin).
    let l = regarder(k); while (l - cible.lacet > Math.PI) l -= Math.PI * 2; while (cible.lacet - l > Math.PI) l += Math.PI * 2;
    cible.lacet = l; cible.tangage = 0;
    // Assez de recul pour voir le tableau entier, même sur un téléphone tenu en hauteur.
    const vf = Math.tan(THREE.MathUtils.degToRad(cible.fov) / 2), vh = vf * camera.aspect;
    const recul = Math.max(2.3, (tableaux[k].w + 0.5) / (2 * vh * 0.82), (tableaux[k].h + 0.5) / (2 * vf * 0.7));
    const d = approche ? Math.max(0, apo - recul) : 0;
    const p = devant(t, d); cible.pos.set(p.x, OEIL, p.z);
    inactif = 0;
    auChangement?.(tableaux[k].o, k, tableaux.length);
    if (calme.matches) { lacet = cible.lacet; tangage = 0; camera.position.copy(cible.pos); }
  }
  function vueEnsemble() {
    actuel = -1; cible.pos.set(0, OEIL, 0); cible.tangage = 0; inactif = 0;
    auChangement?.(null, -1, tableaux.length);
  }

  // Glisser pour regarder ; un clic sans glisser avance vers le tableau visé (ou ouvre sa fiche s'il est déjà devant).
  const souris = new THREE.Vector2(), rayon = new THREE.Raycaster();
  const toiles = tableaux.map((x) => x.toile);
  let appui = null;
  const viser = (e) => {
    const r = rendu.domElement.getBoundingClientRect();
    souris.set(((e.clientX - r.left) / r.width) * 2 - 1, -((e.clientY - r.top) / r.height) * 2 + 1);
    rayon.setFromCamera(souris, camera);
    return rayon.intersectObjects(toiles)[0]?.object.userData.i;
  };
  const el = rendu.domElement;
  el.addEventListener('pointerdown', (e) => { appui = { x: e.clientX, y: e.clientY, l: cible.lacet, p: cible.tangage, bouge: false }; el.setPointerCapture(e.pointerId); inactif = 0; });
  el.addEventListener('pointermove', (e) => {
    if (appui) {
      const dx = e.clientX - appui.x, dy = e.clientY - appui.y;
      if (Math.abs(dx) + Math.abs(dy) > 6) appui.bouge = true;
      if (appui.bouge) {
        const v = 2.4 / el.clientWidth * (camera.fov / 62);
        cible.lacet = appui.l + dx * v * 1.6;
        cible.tangage = Math.max(-0.45, Math.min(0.45, appui.p + dy * v));
      }
    } else if (e.pointerType === 'mouse') {
      el.style.cursor = viser(e) !== undefined ? 'pointer' : 'grab';
    }
  });
  el.addEventListener('pointerup', (e) => {
    const a = appui; appui = null; inactif = 0;
    if (!a || a.bouge) return;
    const i = viser(e);
    if (i === undefined) return;
    if (i === actuel && camera.position.distanceTo(cible.pos) < 0.4) ouvrirFiche(tableaux[i].o);
    else aller(i);
  });
  el.addEventListener('pointercancel', () => { appui = null; });
  el.addEventListener('wheel', (e) => { e.preventDefault(); cible.fov = Math.max(34, Math.min(72, cible.fov + e.deltaY * 0.03)); inactif = 0; }, { passive: false });

  function taille() {
    const w = conteneur.clientWidth || innerWidth, h = conteneur.clientHeight || innerHeight;
    rendu.setSize(w, h, false);
    camera.aspect = w / h;
    // Sur un téléphone en hauteur, on recule un peu le regard pour voir le tableau entier.
    cible.fov = w < h ? 74 : 62;
    camera.updateProjectionMatrix();
  }
  const obs = new ResizeObserver(taille); obs.observe(conteneur);

  function image(t) {
    const dt = Math.min(0.1, (t - dernier) / 1000); dernier = t;
    inactif += dt;
    // Sans geste pendant un moment, en vue d'ensemble : la salle tourne lentement.
    if (actuel < 0 && inactif > 3 && !appui && !calme.matches) cible.lacet -= dt * 0.12;
    const k = calme.matches ? 1 : 1 - Math.pow(0.0025, dt);
    lacet += (cible.lacet - lacet) * k; tangage += (cible.tangage - tangage) * k;
    camera.position.lerp(cible.pos, k * 0.8);
    camera.rotation.set(tangage, lacet, 0);
    if (Math.abs(camera.fov - cible.fov) > 0.01) { camera.fov += (cible.fov - camera.fov) * k; camera.updateProjectionMatrix(); }
    rendu.render(scene, camera);
    if (ouvert) boucle = requestAnimationFrame(image);
  }

  return {
    demarrer() { if (ouvert) return; ouvert = true; taille(); dernier = performance.now(); boucle = requestAnimationFrame(image); },
    arreter() { ouvert = false; cancelAnimationFrame(boucle); },
    aller, vueEnsemble,
    suivant() { aller(actuel < 0 ? 0 : actuel + 1); },
    precedent() { aller(actuel < 0 ? tableaux.length - 1 : actuel - 1); },
    fiche() { if (actuel >= 0) ouvrirFiche(tableaux[actuel].o); },
    get actuel() { return actuel; },
    get nombre() { return tableaux.length; },
    detruire() {
      this.arreter(); obs.disconnect();
      scene.traverse((x) => { x.geometry?.dispose(); const m = x.material; if (m) { m.map?.dispose(); m.dispose(); } });
      rendu.dispose(); el.remove();
    },
  };
}
