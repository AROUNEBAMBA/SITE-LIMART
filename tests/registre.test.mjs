// Tests du registre LIMART : matricules, intégrité, historique, provenance, vérification publique, certificats.
import { test, before, after } from "node:test";
import assert from "node:assert/strict";
import { existsSync, readFileSync, writeFileSync, mkdtempSync } from "node:fs";
import { join } from "node:path";
import { tmpdir } from "node:os";
import { createHmac, createHash } from "node:crypto";
import { spawn } from "node:child_process";
import { chromium } from "playwright-core";
import { navigateurEnFrancais, demarrer, sql, SITE, reinitialiserCollection, RACINE_SITE } from "../outils/environnement.mjs";

const ADMIN = SITE + "admin/";
const MDP = "admin-local-2026";
const EMAIL = "contactlimart@gmail.com";
const SECRET = "JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP";
const PHOTO = join(RACINE_SITE, "img", "libertas.jpg");
const PHP = join(process.env.LOCALAPPDATA || "", "limart-outils", "php", "php.exe");
const OUTILS_CERTIFICAT = existsSync(join(RACINE_SITE, "noyau", "vendor", "fpdf", "fpdf.php")) && existsSync(join(RACINE_SITE, "noyau", "vendor", "php-qrcode", "src", "QRCode.php"));
const SANS_OUTILS = OUTILS_CERTIFICAT ? false : "bibliothèques PDF et QR code pas encore installées dans noyau/vendor";
const tmp = mkdtempSync(join(tmpdir(), "limart-reg-"));
let env, navigateur, ctx, page;

function codeAppli(t = Date.now()) {
  const A = "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567";
  let bits = "";
  for (const c of SECRET) bits += A.indexOf(c).toString(2).padStart(5, "0");
  const cle = Buffer.from(bits.match(/.{8}/g).map((b) => parseInt(b, 2)));
  const pas = Buffer.alloc(8);
  pas.writeBigUInt64BE(BigInt(Math.floor(t / 1000 / 30)));
  const h = createHmac("sha1", cle).update(pas).digest();
  return String((h.readUInt32BE(h[19] & 15) & 0x7fffffff) % 1000000).padStart(6, "0");
}

before(async () => {
  env = await demarrer({ config: "config.test.php" });
  reinitialiserCollection();
  await fetch(SITE + "oeuvres.php"); // base des tests avec les 8 œuvres d'origine
  const exe = ["C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe", "C:/Program Files/Google/Chrome/Application/chrome.exe"].find(existsSync);
  navigateur = navigateurEnFrancais(await chromium.launch({ executablePath: exe, headless: true }));
  ctx = await navigateur.newContext();
  page = await ctx.newPage();
  page.on("dialog", (d) => d.accept());
  await page.goto(ADMIN);
  await page.fill("input[name=email]", EMAIL);
  await page.fill("input[name=mot_de_passe]", MDP);
  await page.click("button[type=submit]");
  await page.fill("#code", codeAppli());
  await page.click("button[type=submit]");
  assert.match(await page.textContent(".flash"), /Connexion sécurisée réussie/);
});

after(async () => {
  await navigateur?.close();
  reinitialiserCollection();
  env?.arreter();
});

const flash = () => page.textContent(".flash");
const val = (requete) => sql(requete).trim();
const jeton = async () => page.inputValue("input[name=jeton] >> nth=0");
/** Envoie un formulaire forgé depuis le navigateur connecté (comme un clic, mais avec des champs choisis). */
async function poster(champs) {
  await page.goto(ADMIN + (champs.registre_id ? "?page=registre_fiche&id=" + champs.registre_id : "?page=registre"));
  const t = await jeton();
  await Promise.all([
    page.waitForNavigation(),
    page.evaluate((c) => {
      const f = document.createElement("form");
      f.method = "post"; // même adresse que la page, comme les vrais formulaires
      for (const [k, v] of Object.entries(c)) { const i = document.createElement("input"); i.type = "hidden"; i.name = k; i.value = v; f.append(i); }
      document.body.append(f); f.submit();
    }, { jeton: t, ...champs }),
  ]);
}

/** Crée une fiche au registre depuis le formulaire, comme l'artiste. Renvoie son id. */
async function creerFiche({ titre, debut, fin, duree, justification, dimensions = "40 × 50 cm", technique = "Acrylique sur toile", materiaux = "" }) {
  await page.goto(ADMIN + "?page=registre_fiche");
  await page.setInputFiles("#photo", PHOTO);
  await page.fill("#r-titre", titre);
  await page.fill("#r-technique", technique);
  await page.fill("#r-materiaux", materiaux);
  await page.fill("#r-dimensions", dimensions);
  if (debut) await page.fill("#r-debut", debut);
  if (fin) await page.fill("#r-fin", fin);
  await page.dispatchEvent("#r-fin", "change");
  if (duree !== undefined) await page.fill("#r-duree", String(duree));
  if (justification) await page.fill("#r-justif", justification);
  await page.click("#form-fiche button[type=submit]");
  return Number(new URL(page.url()).searchParams.get("id"));
}

async function valider(id) {
  await page.goto(ADMIN + "?page=registre_fiche&id=" + id);
  await page.click("text=Valider et attribuer le matricule");
  return val(`SELECT IFNULL(matricule, '') FROM registre_oeuvres WHERE id = ${id}`);
}

/* ---------- Fiches et durée ---------- */

test("chaque œuvre de la collection reçoit une fiche brouillon, avec sa durée reprise du catalogue", async () => {
  await page.goto(ADMIN + "?page=registre");
  assert.match(await flash(), /8 œuvres de la collection ont reçu une fiche brouillon/);
  assert.equal(await page.locator(".reg-table tbody tr").count(), 8);
  assert.equal(val("SELECT COUNT(*) FROM registre_oeuvres WHERE statut = 'brouillon' AND matricule IS NULL"), "8");
  assert.equal(val("SELECT duree_mois FROM registre_oeuvres WHERE titre = 'Libertas'"), "24", "« 2 ans de peinture »");
  assert.equal(val("SELECT duree_mois FROM registre_oeuvres WHERE titre = 'Trône Kemro'"), "18", "« 1 an et 6 mois »");
  assert.match(await page.textContent(".integrite"), /Registre intègre : 8 événements/);
  // pas de doublon au rechargement
  await page.goto(ADMIN + "?page=registre");
  assert.equal(val("SELECT COUNT(*) FROM registre_oeuvres"), "8");
});

test("nouvelle fiche : photo obligatoire, durée calculée depuis les dates, correction manuelle justifiée", async () => {
  await page.goto(ADMIN + "?page=registre_fiche");
  await page.$eval("#photo", (e) => e.removeAttribute("required"));
  await page.fill("#r-titre", "Sans photo");
  await page.click("#form-fiche button[type=submit]");
  assert.match(await page.textContent(".flash.err"), /photographie principale est obligatoire/);
  assert.equal(await page.inputValue("#r-titre"), "Sans photo", "saisie conservée");

  await page.goto(ADMIN + "?page=registre_fiche");
  await page.fill("#r-debut", "2026-06-15");
  await page.fill("#r-fin", "2026-09-10");
  await page.dispatchEvent("#r-fin", "change");
  assert.match(await page.textContent("#duree-calc"), /3 mois/);
  assert.equal(await page.inputValue("#r-duree"), "3", "rempli automatiquement");

  // durée différente du calcul sans justification : refusée côté serveur
  await page.setInputFiles("#photo", PHOTO);
  await page.fill("#r-titre", "Essai durée");
  await page.fill("#r-dimensions", "30 × 30 cm");
  await page.fill("#r-duree", "5");
  await page.click("#form-fiche button[type=submit]");
  assert.match(await page.textContent(".flash.err"), /durée calculée est de 3 mois : pour retenir 5 mois, indiquez la justification/);

  const id = await creerFiche({ titre: "Essai durée", debut: "2026-06-15", fin: "2026-09-10", duree: 5, justification: "Deux mois de séchage entre les couches" });
  assert.match(await flash(), /Fiche créée au registre/);
  assert.equal(val(`SELECT CONCAT(duree_calculee, '/', duree_mois) FROM registre_oeuvres WHERE id = ${id}`), "3/5");
  assert.equal(val(`SELECT date_enregistrement IS NULL FROM registre_oeuvres WHERE id = ${id}`), "1", "date d'enregistrement fixée seulement à la validation");
});

test("refus : finition dans le futur, début après la finition, durée hors limites", async () => {
  for (const [debut, fin, duree, attendu] of [
    ["2026-01-01", "2099-01-01", "", /ne peut pas être dans le futur/],
    ["2026-09-10", "2026-06-15", "", /début doit précéder/],
    ["", "2026-06-15", "120", /entre 1 et 99/],
  ]) {
    await page.goto(ADMIN + "?page=registre_fiche");
    await page.setInputFiles("#photo", PHOTO);
    await page.fill("#r-titre", "Refus");
    await page.$eval("#r-debut", (e, v) => { e.removeAttribute("max"); e.value = v; }, debut);
    await page.$eval("#r-fin", (e, v) => { e.removeAttribute("max"); e.value = v; }, fin);
    await page.$eval("#r-duree", (e, v) => { e.removeAttribute("max"); e.value = v; }, duree);
    await page.click("#form-fiche button[type=submit]");
    assert.match(await page.textContent(".flash.err"), attendu);
  }
  assert.equal(val("SELECT COUNT(*) FROM registre_oeuvres WHERE titre = 'Refus'"), "0");
});

/* ---------- Matricules ---------- */

test("matricule LIM-AAAA-MM-DD-NNN : 001, 002, 003 pour la même combinaison ; compteur indépendant pour une autre", async () => {
  const a = await creerFiche({ titre: "Aube I", debut: "2026-06-12", fin: "2026-09-08" });
  const b = await creerFiche({ titre: "Aube II", debut: "2026-06-02", fin: "2026-09-01" });
  const c = await creerFiche({ titre: "Aube III", debut: "2026-06-20", fin: "2026-09-20" });
  const d = await creerFiche({ titre: "Hiver", debut: "2026-08-15", fin: "2026-12-15" });
  assert.equal(await valider(a), "LIM-2026-09-03-001");
  assert.match(await flash(), /Matricule officiel attribué : LIM-2026-09-03-001/);
  assert.equal(await page.textContent("#matricule-officiel"), "LIM-2026-09-03-001");
  assert.equal(await valider(b), "LIM-2026-09-03-002");
  assert.equal(await valider(d), "LIM-2026-12-04-001", "autre combinaison : son propre compteur");
  assert.equal(await valider(c), "LIM-2026-09-03-003");
  assert.equal(val(`SELECT date_enregistrement = CURDATE() FROM registre_oeuvres WHERE id = ${a}`), "1");
  assert.equal(val("SELECT dernier FROM registre_compteurs WHERE annee = 2026 AND mois = 9 AND duree = 3"), "3");
});

test("une fiche incomplète ne peut pas être validée", async () => {
  const id = await creerFiche({ titre: "Incomplète", dimensions: "" });
  await page.goto(ADMIN + "?page=registre_fiche&id=" + id);
  assert.match(await page.textContent("#validation"), /complétez : .*la date de finition.*les dimensions/);
  await poster({ action: "registre_valider", registre_id: String(id) });
  assert.match(await page.textContent(".flash.err"), /Avant de valider, complétez/);
  assert.equal(val(`SELECT IFNULL(matricule, 'aucun') FROM registre_oeuvres WHERE id = ${id}`), "aucun");
});

test("unicité garantie même avec 8 validations au même instant (processus parallèles)", async () => {
  const ids = [];
  for (let i = 1; i <= 8; i++) {
    sql(`INSERT INTO registre_oeuvres (titre, description, technique, dimensions, date_debut, date_finition, duree_calculee, duree_mois, informations, photo, cree_le, modifie_le)
         VALUES ('Série ${i}', '', 'Acrylique', '20 × 20 cm', '2026-06-01', '2026-09-01', 3, 3, '', 'img/libertas.jpg', NOW(), NOW())`);
    ids.push(Number(val("SELECT MAX(id) FROM registre_oeuvres")));
  }
  const code = 'require "noyau/commun.php"; try { echo registre_attribuer_matricule(db(), (int)$argv[1]); } catch (Throwable $e) { echo "ERREUR ", $e->getMessage(); }';
  const lancer = (id) => new Promise((ok) => {
    const p = spawn(PHP, ["-c", join(process.env.LOCALAPPDATA, "limart-outils", "php", "php.ini"), "-r", code, String(id)], { cwd: RACINE_SITE, env: { ...process.env, LIMART_CONFIG: join(RACINE_SITE, "outils", "config.test.php") } });
    let s = ""; p.stdout.on("data", (d) => (s += d)); p.stderr.on("data", (d) => (s += d)); p.on("close", () => ok(s.trim()));
  });
  const resultats = await Promise.all(ids.map(lancer));
  assert.ok(resultats.every((r) => /^LIM-2026-09-03-\d{3}$/.test(r)), resultats.join(" | "));
  assert.equal(new Set(resultats).size, 8, "aucun doublon");
  assert.deepEqual(resultats.map((r) => Number(r.slice(-3))).sort((x, y) => x - y), [4, 5, 6, 7, 8, 9, 10, 11], "suite continue, sans trou");
  // une seconde validation de la même fiche est refusée
  assert.match(await lancer(ids[0]), /déjà un matricule/);
  assert.equal(val("SELECT COUNT(DISTINCT matricule) = COUNT(matricule) FROM registre_oeuvres"), "1");
});

test("le matricule, les dates et la durée ne peuvent plus être modifiés après validation", async () => {
  const id = Number(val("SELECT id FROM registre_oeuvres WHERE matricule = 'LIM-2026-09-03-001'"));
  await page.goto(ADMIN + "?page=registre_fiche&id=" + id);
  assert.ok(await page.isDisabled("#r-fin"));
  assert.ok(await page.isDisabled("#r-duree"));
  for (const champs of [{ date_finition: "2026-10-01" }, { duree_mois: "7" }, { matricule: "LIM-2026-09-03-999" }]) {
    await poster({ action: "registre_enregistrer", registre_id: String(id), titre: "Aube I", ...champs });
    assert.match(await page.textContent(".flash.err"), /verrouillées|jamais être modifié/);
  }
  assert.equal(val(`SELECT CONCAT(matricule, ' ', date_finition, ' ', duree_mois) FROM registre_oeuvres WHERE id = ${id}`), "LIM-2026-09-03-001 2026-09-08 3");
  // les autres informations restent corrigibles, et c'est journalisé
  await page.goto(ADMIN + "?page=registre_fiche&id=" + id);
  await page.fill("#r-materiaux", "Acrylique, feuille d'or");
  await page.click("#form-fiche button[type=submit]");
  assert.match(await flash(), /Fiche enregistrée/);
  assert.match(await page.textContent("#historique"), /Matériaux : \(vide\) → « Acrylique, feuille d'or »/);
  // une fiche validée ne se supprime jamais
  await poster({ action: "registre_supprimer_brouillon", registre_id: String(id) });
  assert.match(await page.textContent(".flash.err"), /ne peut jamais être supprimée/);
  assert.equal(val(`SELECT COUNT(*) FROM registre_oeuvres WHERE id = ${id}`), "1");
});

test("un brouillon peut être supprimé ; le numéro n'est jamais réattribué", async () => {
  const id = await creerFiche({ titre: "Brouillon à jeter", debut: "2026-06-01", fin: "2026-09-01" });
  await page.goto(ADMIN + "?page=registre_fiche&id=" + id);
  await page.click("text=Supprimer ce brouillon");
  assert.match(await flash(), /brouillon « Brouillon à jeter » a été supprimé/);
  assert.equal(val(`SELECT COUNT(*) FROM registre_oeuvres WHERE id = ${id}`), "0");
  const suivant = await creerFiche({ titre: "Après suppression", debut: "2026-06-01", fin: "2026-09-01" });
  assert.equal(await valider(suivant), "LIM-2026-09-03-012", "continue après 011, sans réutiliser de numéro");
});

/* ---------- Catalogue ---------- */

test("œuvre de la collection : validée, son matricule s'affiche sur le site ; retirée du catalogue, elle reste au registre", async () => {
  const id = Number(val("SELECT id FROM registre_oeuvres WHERE titre = 'Libertas'"));
  await page.goto(ADMIN + "?page=registre_fiche&id=" + id);
  await page.fill("#r-debut", "2024-09-01");
  await page.fill("#r-fin", "2026-09-01");
  await page.dispatchEvent("#r-fin", "change");
  await page.fill("#r-duree", "24");
  await page.click("#form-fiche button[type=submit]");
  assert.equal(await valider(id), "LIM-2026-09-24-001");

  const site = await ctx.newPage();
  await site.goto(SITE);
  await site.waitForSelector("article.work");
  const carte = site.locator("article.work", { has: site.locator("h3", { hasText: "Libertas" }) });
  assert.equal((await carte.locator(".matricule-oeuvre").textContent()).trim(), "N° LIM-2026-09-24-001 · Vérifier l'authenticité");
  await carte.locator("text=Vérifier l'authenticité").click();
  await site.waitForSelector("#verdict");
  assert.equal(await site.getAttribute("#verdict", "data-etat"), "sans_certificat");
  assert.equal(await site.locator("#fiche .mat").textContent(), "LIM-2026-09-24-001");
  const autre = site.locator("article.work", { has: site.locator("h3", { hasText: "Dame Soul" }) });
  await site.goto(SITE); await site.waitForSelector("article.work");
  assert.equal(await autre.locator(".matricule-oeuvre").count(), 0, "pas de matricule pour un brouillon");
  await site.close();

  // « Mes œuvres » : supprimer Libertas du catalogue public
  await page.goto(ADMIN);
  await page.locator(".ligne", { has: page.locator("h2", { hasText: "Libertas" }) }).locator("button", { hasText: "Supprimer" }).click();
  assert.match(await flash(), /« Libertas » a été retirée du site/);
  assert.equal(val(`SELECT CONCAT(IFNULL(oeuvre_id, 'aucun'), ' ', matricule) FROM registre_oeuvres WHERE id = ${id}`), "aucun LIM-2026-09-24-001");
  assert.ok(existsSync(join(RACINE_SITE, val(`SELECT photo FROM registre_oeuvres WHERE id = ${id}`))), "le registre garde sa photo");
  await page.goto(ADMIN + "?page=registre_fiche&id=" + id);
  assert.match(await page.textContent("#historique"), /Retirée du catalogue public/);
  const r = await (await fetch(SITE + "verifier.php?m=LIM-2026-09-24-001")).text();
  assert.match(r, /data-etat="sans_certificat"/, "toujours vérifiable publiquement");
});

test("une œuvre ajoutée à la collection reçoit aussitôt sa fiche au registre", async () => {
  await page.goto(ADMIN + "?page=formulaire");
  await page.setInputFiles("#photo", PHOTO);
  await page.fill("#titre", "Nouvelle venue");
  await page.fill("#creation", "5 mois de peinture");
  await page.click("button[type=submit]");
  assert.match(await flash(), /Sa fiche au registre LIMART est prête/);
  await page.click("text=compléter la fiche de la nouvelle œuvre");
  assert.equal(await page.inputValue("#r-titre"), "Nouvelle venue");
  assert.equal(await page.inputValue("#r-duree"), "5");
  await page.goto(ADMIN);
  assert.match(await page.locator(".ligne", { has: page.locator("h2", { hasText: "Nouvelle venue" }) }).textContent(), /Registre : à valider/);
});

/* ---------- Statuts, provenance, vérification publique ---------- */

test("vérification publique : inconnu, format invalide, signalée puis rétablie, révoquée", async () => {
  const v = async (m) => { const p = await ctx.newPage(); await p.goto(SITE + "verifier.php?m=" + encodeURIComponent(m)); const r = { etat: await p.getAttribute("#verdict", "data-etat"), texte: await p.textContent("main") }; await p.close(); return r; };
  assert.equal((await v("LIM-2031-01-01-001")).etat, "inconnu");
  assert.equal((await v("n'importe quoi")).etat, "format");
  const brouillon = val("SELECT matricule FROM registre_oeuvres WHERE titre = 'Dame Soul'");
  assert.equal(brouillon, "NULL", "un brouillon n'a pas de matricule");

  const id = Number(val("SELECT id FROM registre_oeuvres WHERE matricule = 'LIM-2026-09-03-002'"));
  await page.goto(ADMIN + "?page=registre_fiche&id=" + id);
  await page.selectOption("#n-statut", "signalee");
  await page.fill("#m-statut", "Œuvre déclarée volée le 3 décembre");
  await page.click("text=Changer le statut");
  let r = await v("LIM-2026-09-03-002");
  assert.equal(r.etat, "signalee");
  assert.match(r.texte, /Motif : Œuvre déclarée volée le 3 décembre/);
  await page.selectOption("#n-statut", "enregistree");
  await page.fill("#m-statut", "Œuvre retrouvée");
  await page.click("text=Changer le statut");
  assert.equal((await v("LIM-2026-09-03-002")).etat, "sans_certificat");
  await page.selectOption("#n-statut", "revoquee");
  await page.fill("#m-statut", "Inscription faite par erreur");
  await page.click("text=Changer le statut");
  assert.equal((await v("LIM-2026-09-03-002")).etat, "revoquee");
  assert.match(await page.textContent("#historique"), /Enregistrée → Révoquée · motif : Inscription faite par erreur/);
});

test("provenance : déclaration à vérifier par l'artiste, jamais publiée", async () => {
  const id = Number(val("SELECT id FROM registre_oeuvres WHERE matricule = 'LIM-2026-09-03-001'"));
  await page.goto(ADMIN + "?page=registre_fiche&id=" + id + "#provenance");
  await page.selectOption("#p-type", "premiere_vente");
  await page.fill("#p-date", "2026-11-02");
  await page.fill("#p-acq", "Jeanne Collectionneuse");
  await page.fill("#p-contact", "jeanne@example.com");
  await page.fill("#p-prix", "185 000 €");
  await page.click("text=Enregistrer la déclaration");
  assert.match(await flash(), /ne compte qu'après votre vérification/);
  assert.match(await page.textContent("#provenance"), /À vérifier/);
  await page.fill("#provenance input[name=motif]", "Facture n° 2026-118 reçue");
  await page.click("#provenance button[value=verifiee]");
  assert.match(await flash(), /Changement de propriétaire vérifié/);
  assert.match(await page.textContent("#provenance"), /Vérifiée/);
  const histo = await page.textContent("#historique");
  assert.match(histo, /Changement de propriétaire vérifié/);
  assert.doesNotMatch(histo, /Jeanne|185 000/, "l'historique ne contient pas de données personnelles");
  const publique = await (await fetch(SITE + "verifier.php?m=LIM-2026-09-03-001")).text();
  assert.doesNotMatch(publique, /Jeanne|jeanne@|185 000|Facture/, "rien de privé sur la page publique");
  assert.doesNotMatch(await (await fetch(SITE + "oeuvres.php")).text(), /Jeanne/);
});

test("photos et vidéos complémentaires ajoutées à la fiche", async () => {
  const id = Number(val("SELECT id FROM registre_oeuvres WHERE matricule = 'LIM-2026-09-03-001'"));
  await page.goto(ADMIN + "?page=registre_fiche&id=" + id);
  await page.setInputFiles("#m-fichier", join(RACINE_SITE, "img", "totalites.jpg"));
  await page.fill("#m-leg", "Revers de la toile");
  await page.click("#medias button[type=submit]");
  assert.match(await flash(), /Photographie ajoutée/);
  assert.equal(await page.locator("#medias figure").count(), 1);
  assert.equal(await page.textContent("#medias figcaption"), "Revers de la toile");
});

/* ---------- Sécurité ---------- */

test("un visiteur non connecté ne peut ni valider, ni modifier, ni télécharger", async () => {
  const id = val("SELECT id FROM registre_oeuvres WHERE titre = 'Incomplète'");
  const r = await fetch(ADMIN, { method: "POST", body: new URLSearchParams({ action: "registre_valider", registre_id: id, jeton: "x" }), redirect: "manual" });
  assert.equal(r.status, 303);
  const anonyme = await navigateur.newContext();
  const p = await anonyme.newPage();
  const rep = await p.goto(ADMIN + "?page=registre_fichier&type=signature&id=0");
  assert.notEqual(rep.headers()["content-type"], "image/png");
  assert.ok(await p.isVisible("input[name=mot_de_passe]"), "page de connexion");
  await p.goto(ADMIN + "?page=registre");
  assert.equal(await p.locator(".reg-table").count(), 0);
  await anonyme.close();
  for (const f of ["registre-actions.php", "registre-donnees.php", "registre-vue.php"]) {
    assert.equal((await fetch(ADMIN + f)).status, 404, f + " inaccessible directement");
  }
});

test("historique chaîné : intègre, puis toute falsification est détectée", async () => {
  await page.goto(ADMIN + "?page=registre");
  assert.match(await page.textContent(".integrite"), /✓ Registre intègre/);
  const original = val("SELECT detail FROM registre_historique WHERE type = 'immatriculation' ORDER BY id LIMIT 1");
  const idEv = val("SELECT id FROM registre_historique WHERE type = 'immatriculation' ORDER BY id LIMIT 1");
  sql(`UPDATE registre_historique SET detail = REPLACE(detail, '2026-09-08', '2026-10-08') WHERE id = ${idEv}`);
  await page.goto(ADMIN + "?page=registre");
  assert.match(await page.textContent(".integrite"), new RegExp(`Alerte d'intégrité : L'événement n° ${idEv} a été modifié`));
  sql(`UPDATE registre_historique SET detail = '${original.replace(/\\/g, "\\\\").replace(/'/g, "\\'")}' WHERE id = ${idEv}`);
  await page.goto(ADMIN + "?page=registre");
  assert.match(await page.textContent(".integrite"), /✓ Registre intègre/);
  const dernier = sql("SELECT * FROM registre_historique ORDER BY id DESC LIMIT 1");
  const idDernier = dernier.split("\t")[0];
  sql(`CREATE TEMPORARY TABLE sauvegarde AS SELECT * FROM registre_historique WHERE id = ${idDernier}; DELETE FROM registre_historique WHERE id = ${idDernier}; SELECT 1`);
  await page.goto(ADMIN + "?page=registre");
  assert.match(await page.textContent(".integrite"), /derniers événements de l'historique ont été supprimés/);
  // remise en état pour la suite
  const cols = "registre_id, quand, type, detail, auteur, ip_hash, empreinte_prec, empreinte";
  const ligne = dernier.trim().split("\t");
  sql(`INSERT INTO registre_historique (id, ${cols}) VALUES (${ligne.map((x, i) => (i === 1 && x === "NULL") ? "NULL" : `'${x.replace(/\\/g, "\\\\").replace(/'/g, "\\'")}'`).join(", ")})`);
  await page.goto(ADMIN + "?page=registre");
  assert.match(await page.textContent(".integrite"), /✓ Registre intègre/);
});

test("filtres du registre : recherche par matricule, année, mois, durée, statut", async () => {
  await page.goto(ADMIN + "?page=registre&q=LIM-2026-12");
  assert.deepEqual(await page.$$eval(".reg-table .matricule", (l) => l.map((e) => e.textContent)), ["LIM-2026-12-04-001"]);
  await page.goto(ADMIN + "?page=registre&annee=2026&mois=9&duree=3");
  assert.equal(await page.locator(".reg-table tbody tr").count(), 12);
  await page.goto(ADMIN + "?page=registre&statut=revoquee");
  assert.deepEqual(await page.$$eval(".reg-table .matricule", (l) => l.map((e) => e.textContent)), ["LIM-2026-09-03-002"]);
});

/* ---------- Certificats (PDF, empreinte, QR code) ---------- */

test("certificat : signature requise, émission du PDF, empreinte enregistrée", { skip: SANS_OUTILS }, async () => {
  const id = Number(val("SELECT id FROM registre_oeuvres WHERE matricule = 'LIM-2026-09-03-001'"));
  await page.goto(ADMIN + "?page=registre_fiche&id=" + id);
  assert.match(await page.textContent("#certificat"), /Aucune signature/);
  await page.goto(ADMIN + "?page=registre");
  await page.setInputFiles("#sig-g", join(RACINE_SITE, "img", "artiste.jpg"));
  await page.click("text=Enregistrer la signature");
  assert.match(await flash(), /Signature de l'artiste enregistrée/);
  await page.goto(ADMIN + "?page=registre_fiche&id=" + id);
  assert.match(await page.textContent("#lien-verification"), /verifier\.php\?m=LIM-2026-09-03-001$/);
  await page.click("text=Émettre le certificat");
  assert.match(await flash(), /Certificat d'authenticité émis/);
  const lien = page.locator("#certificat a", { hasText: "Télécharger" }).first();
  const r = await page.request.get(new URL(await lien.getAttribute("href"), ADMIN).href);
  assert.equal(r.headers()["content-type"], "application/pdf");
  assert.match(r.headers()["content-disposition"], /Certificat-LIM-2026-09-03-001-v1\.pdf/);
  const pdf = await r.body();
  assert.equal(pdf.subarray(0, 5).toString(), "%PDF-");
  assert.ok(pdf.length > 20000, "photo, polices et signature intégrées");
  assert.equal(createHash("sha256").update(pdf).digest("hex"), val(`SELECT empreinte FROM certificats WHERE registre_id = ${id} AND version = 1`));
  writeFileSync(join(tmp, "v1.pdf"), pdf);
  writeFileSync(join(RACINE_SITE, "tests", "dernier-certificat.pdf"), pdf); // pour le contrôle visuel
});

test("vérification d'un fichier PDF : l'original est reconnu, une copie modifiée ne l'est pas", { skip: SANS_OUTILS }, async () => {
  const p = await ctx.newPage();
  await p.goto(SITE + "verifier.php");
  await p.setInputFiles("input[name=certificat]", join(tmp, "v1.pdf"));
  await p.click("text=Vérifier le fichier");
  assert.match(await p.textContent("#verdict-fichier"), /Fichier authentique et en vigueur.*LIM-2026-09-03-001/s);
  assert.equal(await p.getAttribute("#verdict", "data-etat"), "valide");
  const modifie = readFileSync(join(tmp, "v1.pdf"));
  modifie[modifie.length - 40] ^= 1;
  writeFileSync(join(tmp, "modifie.pdf"), modifie);
  await p.setInputFiles("input[name=certificat]", join(tmp, "modifie.pdf"));
  await p.click("text=Vérifier le fichier");
  assert.match(await p.textContent("#verdict-fichier"), /Fichier non reconnu/);
  await p.close();
});

test("réédition : même matricule, version 2, l'ancienne est « remplacée » ; puis révocation", { skip: SANS_OUTILS }, async () => {
  const id = Number(val("SELECT id FROM registre_oeuvres WHERE matricule = 'LIM-2026-09-03-001'"));
  await page.goto(ADMIN + "?page=registre_fiche&id=" + id);
  await page.$eval("#motif-reed", (e) => e.removeAttribute("required"));
  await page.click("text=Rééditer le certificat");
  assert.match(await page.textContent(".flash.err"), /motif de la réédition/);
  await page.fill("#motif-reed", "Correction des matériaux");
  await page.click("text=Rééditer le certificat");
  assert.match(await flash(), /Certificat réédité \(version 2\)/);
  assert.equal(val(`SELECT GROUP_CONCAT(CONCAT('v', version, ':', statut) ORDER BY version) FROM certificats WHERE registre_id = ${id}`), "v1:remplace,v2:valide");
  assert.equal(val(`SELECT matricule FROM registre_oeuvres WHERE id = ${id}`), "LIM-2026-09-03-001");
  const p = await ctx.newPage();
  await p.goto(SITE + "verifier.php");
  await p.setInputFiles("input[name=certificat]", join(tmp, "v1.pdf"));
  await p.click("text=Vérifier le fichier");
  assert.match(await p.textContent("#verdict-fichier"), /plus en vigueur.*remplacé par une version plus récente/s);
  await page.fill("#motif-rev", "Certificat déclaré perdu");
  await page.click("text=Révoquer le certificat v2");
  assert.match(await flash(), /Certificat révoqué/);
  await p.goto(SITE + "verifier.php?m=LIM-2026-09-03-001");
  assert.equal(await p.getAttribute("#verdict", "data-etat"), "certificat_revoque");
  assert.doesNotMatch(await p.textContent("main"), /déclaré perdu/, "le motif de révocation du certificat reste privé");
  await p.close();
  await page.goto(ADMIN + "?page=registre");
  assert.match(await page.textContent(".integrite"), /✓ Registre intègre/);
});

test("QR code : il contient exactement l'adresse de vérification de l'œuvre", { skip: SANS_OUTILS }, async () => {
  const url = SITE + "verifier.php?m=LIM-2026-09-03-001";
  const code = 'require "noyau/certificat.php"; echo (new chillerlan\\QRCode\\QRCode())->readFromBlob(qr_png($argv[1]))->data;';
  const lu = await new Promise((ok) => {
    const p = spawn(PHP, ["-c", join(process.env.LOCALAPPDATA, "limart-outils", "php", "php.ini"), "-r", code, url], { cwd: RACINE_SITE, env: { ...process.env, LIMART_CONFIG: join(RACINE_SITE, "outils", "config.test.php") } });
    let s = ""; p.stdout.on("data", (d) => (s += d)); p.stderr.on("data", (d) => (s += d)); p.on("close", () => ok(s.trim()));
  });
  assert.equal(lu, url);
});
