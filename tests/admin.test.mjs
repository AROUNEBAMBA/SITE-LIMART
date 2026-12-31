// Tests de l'espace de gestion des œuvres (ajout, modification, masquage, ordre, suppression, sécurité).
import { test, before, after } from "node:test";
import assert from "node:assert/strict";
import { existsSync, writeFileSync, mkdtempSync, readdirSync, readFileSync } from "node:fs";
import { join } from "node:path";
import { tmpdir } from "node:os";
import { createHmac } from "node:crypto";
import { chromium } from "playwright-core";
import { navigateurEnFrancais, demarrer, sql, SITE, reinitialiserCollection, RACINE_SITE } from "../outils/environnement.mjs";

const ADMIN = SITE + "admin/";
const MDP = "admin-local-2026";
const EMAIL = "contactlimart@gmail.com";
const SECRET = "JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP"; // même clé que outils/config.test.php

/** Code à 6 chiffres affiché par l'application du téléphone (RFC 6238). */
function codeAppli(t = Date.now()) {
  const A = "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567";
  let bits = "";
  for (const c of SECRET) bits += A.indexOf(c).toString(2).padStart(5, "0");
  const cle = Buffer.from(bits.match(/.{8}/g).map((b) => parseInt(b, 2)));
  const pas = Buffer.alloc(8);
  pas.writeBigUInt64BE(BigInt(Math.floor(t / 1000 / 30)));
  const h = createHmac("sha1", cle).update(pas).digest();
  const o = h[19] & 15;
  return String((h.readUInt32BE(o) & 0x7fffffff) % 1000000).padStart(6, "0");
}

async function identifiants(p, mdp, email = EMAIL) {
  await p.fill("input[name=email]", email);
  await p.fill("input[name=mot_de_passe]", mdp);
  await p.click("button[type=submit]");
}

async function seConnecter(p, code) {
  await p.goto(ADMIN);
  if (await p.isVisible("#code")) await p.click("text=Annuler et recommencer"); // étape 2 restée ouverte
  await identifiants(p, MDP);
  await p.fill("#code", code);
  await p.click("button[type=submit]");
}
const PHOTO = join(RACINE_SITE, "img", "libertas.jpg");
const PHOTO2 = join(RACINE_SITE, "img", "totalites.jpg");
let env, navigateur, ctx, page;
const tmp = mkdtempSync(join(tmpdir(), "limart-"));

before(async () => {
  env = await demarrer({ config: "config.test.php" });
  reinitialiserCollection();
  await fetch(SITE + "oeuvres.php"); // crée la base avec les 7 œuvres d'origine
  const exe = ["C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe", "C:/Program Files/Google/Chrome/Application/chrome.exe"].find(existsSync);
  navigateur = navigateurEnFrancais(await chromium.launch({ executablePath: exe, headless: true }));
  ctx = await navigateur.newContext();
  page = await ctx.newPage();
  page.on("dialog", (d) => d.accept());
});

after(async () => {
  await navigateur?.close();
  reinitialiserCollection();
  env?.arreter();
});

const publiques = async () => (await (await fetch(SITE + "oeuvres.php")).json());
const titres = async () => (await publiques()).map((o) => o.t);
const flash = () => page.textContent(".flash");
const ligne = (titre) => page.locator(".ligne", { has: page.locator("h2", { hasText: titre }) });
const fichierDe = async (titre) => (await publiques()).find((o) => o.t === titre)?.img;

async function siteAffiche() {
  const p = await ctx.newPage();
  const erreurs = [];
  p.on("pageerror", (e) => erreurs.push(e.message));
  await p.goto(SITE);
  await p.waitForSelector("article.work");
  const r = {
    titres: await p.$$eval("article.work h3", (l) => l.map((e) => e.textContent)),
    compte: await p.textContent("#col-compte"),
    options: await p.$$eval("#oeuvre option", (l) => l.map((e) => e.textContent)),
    prix: await p.$$eval("article.work .price", (l) => l.map((e) => e.textContent)),
    erreurs,
  };
  await p.close();
  return r;
}

/* ---------- Accès ---------- */

test("sans connexion : page de connexion, et aucune action possible", async () => {
  await page.goto(ADMIN);
  assert.ok(await page.isVisible("input[name=mot_de_passe]"));
  assert.equal(await page.locator(".ligne").count(), 0);
  // Tentative de suppression directe sans être connecté
  const r = await fetch(ADMIN, { method: "POST", body: new URLSearchParams({ action: "supprimer", id: "1", jeton: "x" }), redirect: "manual" });
  assert.equal(r.status, 303);
  assert.equal((await titres()).length, 8);
});

test("mauvais mot de passe refusé", async () => {
  await page.goto(ADMIN);
  await identifiants(page, "mauvais");
  assert.match(await flash(), /Identifiants incorrects/);
  assert.ok(await page.isVisible("input[name=mot_de_passe]"));
});

test("adresse e-mail non autorisée refusée, même avec le bon mot de passe", async () => {
  await page.goto(ADMIN);
  await identifiants(page, MDP, "pirate@example.com");
  assert.match(await flash(), /Identifiants incorrects/);
  sql("DELETE FROM connexions_admin");
});

test("bon mot de passe : le code du téléphone est demandé, un faux code est refusé", async () => {
  await page.goto(ADMIN);
  await identifiants(page, MDP);
  assert.ok(await page.isVisible("#code"), "étape 2 affichée");
  assert.equal(await page.locator(".ligne").count(), 0, "pas encore d'accès aux œuvres");
  const faux = String((Number(codeAppli()) + 1) % 1000000).padStart(6, "0");
  await page.fill("#code", faux);
  await page.click("button[type=submit]");
  assert.match(await flash(), /Code incorrect/);
  assert.ok(await page.isVisible("#code"), "on peut réessayer");
  assert.equal(await page.locator(".ligne").count(), 0);
  // sans être passé par le mot de passe, saisir un code ne sert à rien
  const autre = await navigateur.newContext();
  const p2 = await autre.newPage();
  await p2.goto(ADMIN);
  const jeton = await p2.inputValue("input[name=jeton]");
  await p2.request.post(ADMIN, { form: { action: "verifier_code", code: codeAppli(), jeton } });
  await p2.goto(ADMIN);
  assert.equal(await p2.locator(".ligne").count(), 0);
  await autre.close();
  await page.click("text=Annuler et recommencer");
  sql("DELETE FROM connexions_admin");
});

test("après 5 erreurs, la connexion est bloquée 15 minutes (même avec le bon mot de passe)", async () => {
  await page.goto(ADMIN);
  for (let i = 0; i < 5; i++) await identifiants(page, "mauvais" + i);
  await identifiants(page, MDP);
  assert.match(await flash(), /Trop de tentatives/);
  assert.ok(await page.isVisible("input[name=mot_de_passe]"));
  sql("DELETE FROM connexions_admin");
});

test("code de secours : une connexion, puis il ne fonctionne plus", async () => {
  await seConnecter(page, "test-abcd-efgh");
  assert.match(await flash(), /code de secours.*Il vous reste 0/s);
  assert.ok((await page.locator(".ligne").count()) > 0);
  await page.click("text=Se déconnecter");
  await seConnecter(page, "TEST-ABCD-EFGH");
  assert.match(await flash(), /Code incorrect/);
  assert.equal(await page.locator(".ligne").count(), 0);
  sql("DELETE FROM connexions_admin");
});

test("connexion avec le code du téléphone : la liste montre les 8 œuvres ; le même code ne resert pas", async () => {
  const code = codeAppli();
  await seConnecter(page, code);
  assert.match(await flash(), /Connexion sécurisée réussie/);
  const liste = await page.$$eval(".ligne h2", (l) => l.map((e) => e.firstChild.textContent)); // titre sans les étiquettes
  assert.deepEqual(liste, ["Souverain", "Dame Soul", "Éjecteur de conscience", "Libertas", "Trône Kemro", "L'Ainsi et l'avant", "Les totalités", "Solide gloire"]);
  // Quelqu'un qui aurait vu ce code (et volé le mot de passe) ne peut pas le réutiliser.
  const autre = await navigateur.newContext();
  const p2 = await autre.newPage();
  await seConnecter(p2, code);
  assert.match(await p2.textContent(".flash"), /déjà être utilisé|déjà d'être utilisé|déjà utilisé/);
  assert.equal(await p2.locator(".ligne").count(), 0);
  await autre.close();
  sql("DELETE FROM connexions_admin");
});

/* ---------- Ajouter ---------- */

test("ajouter une œuvre avec sa photo : elle apparaît sur le site, à la fin", async () => {
  await page.click("text=+ Ajouter une œuvre");
  await page.setInputFiles("#photo", PHOTO);
  await page.fill("#titre", "Aube intérieure");
  await page.fill("#dimensions", "60 × 80 cm");
  await page.fill("#creation", "3 mois de peinture");
  await page.fill("#prix", "120 000 €");
  await page.fill("#texte", "Une lumière qui se lève du dedans.");
  await page.fill("#description_image", "halo doré sur fond bleu nuit");
  await page.click("button[type=submit]");
  assert.match(await flash(), /« Aube intérieure » a été ajoutée/);

  const o = (await publiques()).at(-1);
  assert.equal(o.t, "Aube intérieure");
  assert.equal(o.id, "aube-interieure");
  assert.equal(o.p, "120 000 €");
  assert.match(o.img, /^img\/oeuvres\/aube-interieure-[a-f0-9]{8}\.jpg$/);
  assert.ok(existsSync(join(RACINE_SITE, o.img)), "photo enregistrée");
  assert.ok(o.w <= 2400 && o.h <= 2400 && o.w > 0);
  assert.equal((await fetch(SITE + o.img)).status, 200);

  const s = await siteAffiche();
  assert.equal(s.titres.length, 9);
  assert.equal(s.titres.at(-1), "Aube intérieure");
  assert.equal(s.compte, "Neuf œuvres originales. Neuf pièces uniques.");
  assert.ok(s.options.includes("Aube intérieure"), "proposée dans le formulaire de contact");
  assert.deepEqual(s.erreurs, []);
});

test("refus : nouvelle œuvre sans photo", async () => {
  await page.goto(ADMIN + "?page=formulaire");
  await page.$eval("#photo", (e) => e.removeAttribute("required"));
  await page.fill("#titre", "Sans photo");
  await page.click("button[type=submit]");
  assert.match(await page.textContent(".flash.err"), /photo est obligatoire/);
  assert.equal(await page.inputValue("#titre"), "Sans photo", "la saisie est conservée");
  assert.ok(!(await titres()).includes("Sans photo"));
});

test("refus : faux fichier image (script caché) — rien n'est enregistré", async () => {
  const faux = join(tmp, "piege.jpg");
  writeFileSync(faux, "<?php echo 'pirate'; ?>");
  await page.goto(ADMIN + "?page=formulaire");
  await page.setInputFiles("#photo", faux);
  await page.fill("#titre", "Piège");
  await page.click("button[type=submit]");
  assert.match(await page.textContent(".flash.err"), /Format non accepté/);
  assert.ok(!(await titres()).includes("Piège"));
});

test("refus : titre vide", async () => {
  await page.goto(ADMIN + "?page=formulaire");
  await page.$eval("#titre", (e) => e.removeAttribute("required"));
  await page.setInputFiles("#photo", PHOTO);
  await page.click("button[type=submit]");
  assert.match(await page.textContent(".flash.err"), /titre est obligatoire/);
});

/* ---------- Modifier ---------- */

test("modifier le prix et le texte : le site est mis à jour", async () => {
  await page.goto(ADMIN);
  await ligne("Aube intérieure").locator("text=Modifier").click();
  assert.equal(await page.inputValue("#prix"), "120 000 €");
  await page.fill("#prix", "135 000 €");
  await page.fill("#texte", "Texte revu.");
  await page.click("button[type=submit]");
  assert.match(await flash(), /mise à jour/);
  const o = (await publiques()).find((x) => x.t === "Aube intérieure");
  assert.equal(o.p, "135 000 €");
  assert.equal(o.x, "Texte revu.");
  assert.ok((await siteAffiche()).prix.includes("135 000 €"));
});

test("remplacer la photo : l'ancienne est supprimée du serveur", async () => {
  const avant = await fichierDe("Aube intérieure");
  await page.goto(ADMIN);
  await ligne("Aube intérieure").locator("text=Modifier").click();
  await page.setInputFiles("#photo", PHOTO2);
  await page.click("button[type=submit]");
  const apres = await fichierDe("Aube intérieure");
  assert.notEqual(apres, avant);
  assert.ok(existsSync(join(RACINE_SITE, apres)));
  assert.ok(!existsSync(join(RACINE_SITE, avant)), "ancienne photo effacée");
});

test("modifier sans nouvelle photo : la photo actuelle est gardée", async () => {
  const avant = await fichierDe("Aube intérieure");
  await page.goto(ADMIN);
  await ligne("Aube intérieure").locator("text=Modifier").click();
  await page.fill("#dimensions", "65 × 81 cm");
  await page.click("button[type=submit]");
  assert.equal(await fichierDe("Aube intérieure"), avant);
});

/* ---------- Masquer / ordre ---------- */

test("masquer une œuvre la retire du site sans la supprimer, puis la réafficher", async () => {
  await page.goto(ADMIN);
  await ligne("Libertas").locator("button", { hasText: "Masquer" }).click();
  assert.ok(!(await titres()).includes("Libertas"));
  assert.ok(await ligne("Libertas").locator(".badge", { hasText: "Masquée" }).isVisible());
  const s = await siteAffiche();
  assert.ok(!s.titres.includes("Libertas"));
  assert.equal(s.titres.length, 8);
  await ligne("Libertas").locator("button", { hasText: "Afficher" }).click();
  assert.ok((await titres()).includes("Libertas"));
});

test("statut de vente : marquer vendu, puis remettre en vente, depuis la liste ou la fiche", async () => {
  await page.goto(ADMIN);
  assert.equal(await ligne("Souverain").locator(".badge.vendu").textContent(), "Vendu");
  assert.equal(await ligne("Libertas").locator(".badge.en-vente").textContent(), "En vente");
  await ligne("Libertas").locator("button", { hasText: "Marquer vendu" }).click();
  assert.match(await page.textContent(".flash"), /« Libertas » est maintenant marquée « Vendu »/);
  let s = await siteAffiche();
  assert.ok(!s.options.includes("Libertas"), "plus proposée à l'achat");
  assert.equal(sql("SELECT vente FROM oeuvres WHERE titre = 'Libertas'").trim(), "vendu");
  await ligne("Libertas").locator("button", { hasText: "Remettre en vente" }).click();
  assert.ok((await siteAffiche()).options.includes("Libertas"));
  // depuis la fiche « Modifier »
  await ligne("Libertas").locator("text=Modifier").click();
  assert.equal(await page.inputValue("#vente"), "en_vente");
  await page.selectOption("#vente", "vendu");
  await page.click("button[type=submit]");
  assert.equal(sql("SELECT vente FROM oeuvres WHERE titre = 'Libertas'").trim(), "vendu");
  await ligne("Libertas").locator("text=Modifier").click();
  await page.selectOption("#vente", "en_vente");
  await page.click("button[type=submit]");
  assert.equal(sql("SELECT vente FROM oeuvres WHERE titre = 'Libertas'").trim(), "en_vente");
});

test("changer l'ordre : monter une œuvre", async () => {
  await page.goto(ADMIN);
  await ligne("Aube intérieure").locator("button[value=monter]").click();
  const t = await titres();
  assert.equal(t.at(-2), "Aube intérieure");
  assert.equal(t.at(-1), "Solide gloire");
  // La première ne peut pas monter, la dernière ne peut pas descendre
  assert.ok(await page.locator(".ligne").first().locator("button[value=monter]").isDisabled());
  assert.ok(await page.locator(".ligne").last().locator("button[value=descendre]").isDisabled());
});

/* ---------- Supprimer ---------- */

test("supprimer une œuvre ajoutée : retirée du site et photo effacée", async () => {
  const fichier = await fichierDe("Aube intérieure");
  await page.goto(ADMIN);
  await ligne("Aube intérieure").locator("button", { hasText: "Supprimer" }).click();
  assert.match(await flash(), /retirée du site/);
  assert.ok(!(await titres()).includes("Aube intérieure"));
  assert.ok(!existsSync(join(RACINE_SITE, fichier)));
});

test("supprimer une œuvre d'origine : retirée du site (la photo d'origine reste dans img/)", async () => {
  await page.goto(ADMIN);
  await ligne("Trône Kemro").locator("button", { hasText: "Supprimer" }).click();
  assert.ok(!(await titres()).includes("Trône Kemro"));
  assert.ok(existsSync(join(RACINE_SITE, "img", "trone-kemro.jpg")));
  const s = await siteAffiche();
  assert.equal(s.compte, "Sept œuvres originales. Sept pièces uniques.");
  assert.ok(!s.options.includes("Trône Kemro"));
});

/* ---------- Sécurité ---------- */

test("action refusée si le jeton de sécurité est absent ou faux (attaque depuis un autre site)", async () => {
  const id = sql("SELECT id FROM oeuvres WHERE titre = 'Dame Soul'").trim();
  const r = await page.request.post(ADMIN, { form: { action: "supprimer", id, jeton: "faux" }, maxRedirects: 0 });
  assert.equal(r.status(), 303);
  assert.ok((await titres()).includes("Dame Soul"));
});

test("un titre contenant du code ne s'exécute pas sur le site", async () => {
  await page.goto(ADMIN + "?page=formulaire");
  await page.setInputFiles("#photo", PHOTO);
  await page.fill("#titre", '<img src=x onerror="window.pirate=1">Test');
  await page.click("button[type=submit]");
  const p = await ctx.newPage();
  await p.goto(SITE);
  await p.waitForSelector("article.work");
  assert.equal(await p.evaluate(() => window.pirate), undefined);
  assert.ok((await p.$$eval("article.work h3", (l) => l.map((e) => e.textContent))).includes('<img src=x onerror="window.pirate=1">Test'));
  await p.close();
});

/* ---------- Messages reçus par le formulaire du site ---------- */

test("un visiteur écrit depuis le site : son message, son e-mail et son téléphone apparaissent dans l'espace artiste", async () => {
  try { sql("DELETE FROM demandes"); } catch { /* table créée plus bas */ }
  // 1. Un visiteur remplit le formulaire « Contact » du site
  const visiteur = await navigateur.newContext();
  const v = await visiteur.newPage();
  await v.goto(SITE);
  await v.waitForSelector("article.work");
  await v.locator('#commandes a[data-oeuvre="Commande"]').click();
  await v.fill("#nom", "Awa Koné");
  await v.fill("#email", "awa.kone@example.com");
  await v.fill("#tel", "07 12 34 56 78");
  await v.fill("#msg", "Bonjour,\nje veux passer une commande pour mon salon.\n<script>window.pirate=1</script>");
  await v.click("button[type=submit]");
  await v.waitForFunction(() => document.querySelector("#note").textContent.length > 0, null, { timeout: 20000 });
  await visiteur.close();

  // 2. L'artiste voit l'alerte et le compteur dans son espace
  await page.goto(ADMIN);
  assert.match(await page.textContent(".alerte-messages"), /1 nouveau message/);
  assert.equal((await page.textContent(".pastille")).trim(), "1");

  // 3. Page Messages : tout est là
  await page.click(".alerte-messages");
  const m = page.locator("article.message").first();
  assert.equal((await m.locator("h2").textContent()).replace(/\s+/g, " ").trim(), "Awa Koné Nouveau");
  assert.equal(await m.locator('a[href="mailto:awa.kone@example.com"]').first().textContent(), "awa.kone@example.com");
  assert.equal(await m.locator('a[href="tel:0712345678"]').first().textContent(), "07 12 34 56 78");
  assert.equal((await m.locator(".coord div:nth-child(3) dd").textContent()).trim(), "Commande d'une œuvre sur mesure");
  assert.equal(await m.locator(".message-texte").textContent(), "Bonjour,\nje veux passer une commande pour mon salon.\n<script>window.pirate=1</script>");
  assert.equal(await page.evaluate(() => window.pirate), undefined, "le code du visiteur ne s'exécute pas");
  assert.ok(await m.locator("text=Appeler").isVisible());
  assert.match(await m.locator("text=Répondre par e-mail").getAttribute("href"), /^mailto:awa\.kone@example\.com\?subject=/);

  // 4. Marquer comme traité : le compteur disparaît, le message reste
  await m.locator("text=Marquer comme traité").click();
  assert.match(await page.locator("article.message").first().textContent(), /Traité/);
  assert.equal(await page.locator(".pastille").count(), 0);
  await page.locator("article.message").first().locator("text=Remettre en nouveau").click();
  assert.equal((await page.textContent(".pastille")).trim(), "1");

  // 5. Supprimer
  await page.locator("article.message").first().locator("button", { hasText: "Supprimer" }).click();
  assert.match(await flash(), /message de Awa Koné a été supprimé/);
  assert.equal(await page.locator("article.message").count(), 0);
  assert.match(await page.textContent(".vide"), /Aucun message/);
});

test("un message sans téléphone ni texte s'affiche quand même ; les messages sont invisibles sans connexion", async () => {
  sql("INSERT INTO demandes (recue_le, nom, email, telephone, oeuvre, message, statut, ip_hash) VALUES (NOW(), 'Paul', 'paul@example.com', '', 'Libertas', '', 'envoyee', 'x')");
  await page.goto(ADMIN + "?page=messages");
  const m = page.locator("article.message").first();
  assert.match(await m.textContent(), /non indiqué/);
  assert.equal((await m.locator(".coord div:nth-child(3) dd").textContent()).trim(), "Achat du tableau « Libertas »");
  assert.equal(await m.locator("text=Appeler").count(), 0);
  const anonyme = await navigateur.newContext();
  const p = await anonyme.newPage();
  await p.goto(ADMIN + "?page=messages");
  assert.ok(!(await p.content()).includes("paul@example.com"));
  await anonyme.close();
  sql("DELETE FROM demandes");
});

/* ---------- Publicité (texte, photo, vidéo) ---------- */

const tousFichiersPub = () => readdirSync(join(RACINE_SITE, "img", "pub")).filter((f) => f.startsWith("pub-"));
const pubDejaLa = new Set(tousFichiersPub()); // fichiers de « npm run local » : les tests n'y touchent pas
const fichiersPub = () => tousFichiersPub().filter((f) => !pubDejaLa.has(f));
async function pubDuSite() {
  const p = await ctx.newPage();
  const erreurs = [];
  p.on("pageerror", (e) => erreurs.push(e.message));
  await p.goto(SITE);
  await p.waitForSelector("article.work");
  await p.waitForTimeout(300);
  const bande = p.locator("#pub");
  // L'affiche est la petite barre tout en haut ; elle défile en boucle (des copies suivent le premier groupe).
  const box = p.locator("#pub .bandeau-groupe:not(.copie)");
  if (await bande.isVisible()) {
    await p.waitForFunction(() => [...document.querySelectorAll("#pub img")].every((i) => i.complete), null, { timeout: 5000 }).catch(() => {});
  }
  const r = {
    visible: await bande.isVisible(),
    titre: (await box.locator("h2").count()) ? await box.locator("h2").textContent() : null,
    texte: (await box.locator("p").count()) ? await box.locator("p").textContent() : null,
    img: (await box.locator("img").count()) ? await box.locator("img").evaluate((i) => ({ src: i.getAttribute("src"), ok: i.complete && i.naturalWidth > 0 })) : null,
    video: (await box.locator("video").count()) ? await box.locator("video").evaluate((v) => new Promise((ok) => {
      const fin = () => ok({ src: v.getAttribute("src"), muted: v.muted, controls: v.controls, lisible: v.readyState >= 1 });
      if (v.readyState >= 1) fin(); else { v.addEventListener("loadedmetadata", fin, { once: true }); v.addEventListener("error", fin, { once: true }); setTimeout(fin, 5000); }
    })) : null,
    // La publicité est la petite barre tout en haut du site, au-dessus du menu.
    apresSousTitre: await p.evaluate(() => !!document.querySelector("#pub").closest("header")),
    erreurs,
  };
  await p.close();
  return r;
}

async function videoDeTest(essai = 1) {
  // Petite vidéo WebM fabriquée par le navigateur (2 secondes de couleurs qui bougent).
  const p = await ctx.newPage();
  await p.goto(SITE + "img/libertas.jpg");
  const b64 = await p.evaluate(() => new Promise((ok) => {
    const c = Object.assign(document.createElement("canvas"), { width: 320, height: 180 });
    const g = c.getContext("2d");
    const rec = new MediaRecorder(c.captureStream(25), { mimeType: "video/webm" });
    const morceaux = [];
    rec.ondataavailable = (e) => morceaux.push(e.data);
    rec.onstop = async () => { const buf = await new Blob(morceaux).arrayBuffer(); let s = ""; new Uint8Array(buf).forEach((x) => (s += String.fromCharCode(x))); ok(btoa(s)); };
    let i = 0;
    const t = setInterval(() => { g.fillStyle = `hsl(${(i += 12) % 360} 80% 50%)`; g.fillRect(0, 0, 320, 180); g.fillStyle = "#fff"; g.font = "40px serif"; g.fillText("LIMART", 90, 105); }, 40);
    rec.start(200);
    setTimeout(() => { clearInterval(t); rec.stop(); }, 2000);
  }));
  await p.close();
  const octets = Buffer.from(b64, "base64");
  // Quand l'ordinateur est très occupé, le navigateur rend parfois un enregistrement vide : on recommence.
  if (octets.length < 2000 && essai < 3) return videoDeTest(essai + 1);
  const f = join(tmp, "pub.webm");
  writeFileSync(f, octets);
  return f;
}

test("sans publicité, rien ne s'affiche sous le titre", async () => {
  const r = await pubDuSite();
  assert.equal(r.visible, false);
  assert.deepEqual(r.erreurs, []);
});

test("publicité texte : refusée vide, puis affichée juste sous « Œuvres de Lima Bamba »", async () => {
  await page.goto(ADMIN + "?page=publicite");
  await page.click("text=Enregistrer la publicité");
  assert.match(await page.textContent(".flash.err"), /au moins un titre, un texte, une photo ou une vidéo/);
  await page.fill("#pub-titre", "Exposition à Paris");
  await page.fill("#pub-texte", "Du 10 au 20 janvier.\nEntrée libre.");
  await page.click("text=Enregistrer la publicité");
  assert.match(await flash(), /affichée sur le site/);
  const r = await pubDuSite();
  assert.equal(r.visible, true);
  assert.equal(r.apresSousTitre, true);
  assert.equal(r.titre, "Exposition à Paris");
  assert.equal(r.texte, "Du 10 au 20 janvier.\nEntrée libre.");
  assert.equal(r.img, null);
  assert.deepEqual(r.erreurs, []);
});

test("publicité photo : la photo s'affiche sur le site", async () => {
  await page.goto(ADMIN + "?page=publicite");
  await page.setInputFiles("#fichier", PHOTO);
  assert.ok(await page.isVisible("#apercu-pub"), "aperçu avant envoi");
  await page.fill("#pub-titre", "Nouvelle toile");
  await page.fill("#pub-texte", "");
  await page.click("text=Enregistrer la publicité");
  assert.match(await flash(), /affichée sur le site/);
  const r = await pubDuSite();
  assert.match(r.img.src, /^img\/pub\/pub-[a-f0-9]{8}\.jpg$/);
  assert.ok(r.img.ok, "image chargée");
  assert.equal(r.titre, "Nouvelle toile");
  assert.equal(r.texte, null);
  assert.equal(fichiersPub().length, 1);
});

test("publicité vidéo : la vidéo s'ajoute à la photo (les deux ensemble) et se lit sur le site", async () => {
  const video = await videoDeTest();
  await page.goto(ADMIN + "?page=publicite");
  assert.match(await page.getAttribute("#pub-video", "accept"), /video\/mp4/);
  await page.setInputFiles("#pub-video", video);
  assert.ok(await page.isVisible("#apercu-video"), "aperçu avant envoi");
  await page.fill("#pub-titre", "Lima Bamba à l'atelier");
  await page.click("text=Enregistrer la publicité");
  assert.match(await flash(), /affichée sur le site/);
  const r = await pubDuSite();
  assert.match(r.video.src, /^img\/pub\/pub-[a-f0-9]{12}\.webm$/);
  assert.equal(r.video.muted, true, "la petite vidéo de l'affiche tourne sans le son");
  // Un clic sur la petite vidéo l'agrandit, avec les commandes pour mettre le son.
  {
    const p = await ctx.newPage();
    await p.goto(SITE);
    await p.waitForSelector("#pub .bandeau-groupe:not(.copie) .vignette.video");
    // La bande défile : on clique l'élément, même s'il est à ce moment hors de la petite fenêtre.
    await p.locator("#pub .bandeau-groupe:not(.copie) .vignette.video").evaluate((e) => e.click());
    await p.waitForSelector("#media[open] video");
    assert.equal(await p.getAttribute("#media video", "src"), r.video.src);
    assert.equal(await p.locator("#media video").evaluate((v) => v.controls), true, "le visiteur peut mettre le son");
    await p.close();
  }
  assert.equal(r.video.lisible, true, "le navigateur lit la vidéo");
  assert.equal(r.titre, "Lima Bamba à l'atelier");
  assert.ok(r.img?.ok, "la photo reste, avec la vidéo");
  assert.deepEqual(fichiersPub().sort(), [r.img.src, r.video.src].map((s) => s.split("/").pop()).sort());
  assert.deepEqual(r.erreurs, []);
});

test("refus : faux fichier vidéo (script caché) — la vidéo actuelle est gardée", async () => {
  const avant = fichiersPub();
  const faux = join(tmp, "piege.mp4");
  writeFileSync(faux, "<?php echo 'pirate'; ?>");
  await page.goto(ADMIN + "?page=publicite");
  await page.setInputFiles("#pub-video", faux);
  await page.click("text=Enregistrer la publicité");
  assert.match(await page.textContent(".flash.err"), /Format non accepté/);
  assert.deepEqual(fichiersPub(), avant);
  assert.ok((await pubDuSite()).video, "la vidéo est toujours sur le site");
});

const fichiersAffiche = () => readdirSync(join(RACINE_SITE, "img", "pub")).filter((f) => f.startsWith("affiche-") && !pubDejaLa.has(f));

test("affiche : plusieurs photos avec leur description, petites sur le site et agrandies au clic avec le texte", async () => {
  await page.goto(ADMIN + "?page=publicite");
  assert.match(await page.textContent("#photos-affiche"), /Photos de l'affiche/);
  // Refus d'un faux fichier
  const faux = join(tmp, "piege.jpg");
  writeFileSync(faux, "<?php echo 'pirate'; ?>");
  await page.setInputFiles("#affiche-fichier", faux);
  await page.click("text=Ajouter à l'affiche");
  assert.ok(await page.locator(".flash.err").isVisible(), "faux fichier refusé");
  assert.deepEqual(fichiersAffiche(), []);
  // Deux photos, chacune avec son titre et sa description
  for (const [titre, texte] of [["Vernissage", "Les nouvelles toiles présentées au public.\nEntrée libre."], ["À l'atelier", "Lima Bamba au travail."]]) {
    await page.goto(ADMIN + "?page=publicite");
    await page.setInputFiles("#affiche-fichier", PHOTO);
    assert.ok(await page.isVisible("#affiche-apercu"), "aperçu avant envoi");
    await page.fill("#affiche-titre", titre);
    await page.fill("#affiche-description", texte);
    await page.click("text=Ajouter à l'affiche");
    assert.match(await flash(), /ajouté à l'affiche/);
  }
  assert.equal(fichiersAffiche().length, 2);
  // Modifier le texte d'une photo, puis la faire monter en premier
  const ligne2 = page.locator(".affiche-ligne").nth(1);
  await ligne2.locator("textarea").fill("Lima Bamba au travail, à l'atelier.");
  await ligne2.locator("button", { hasText: "Enregistrer le texte" }).click();
  assert.match(await flash(), /texte de la photo est enregistré/);
  await page.locator(".affiche-ligne").nth(1).locator("button[aria-label=Monter]").click();
  assert.equal(await page.locator(".affiche-ligne").first().locator("input[name=titre]").inputValue(), "À l'atelier");

  // Sur le site : petites photos sous l'affiche, dans le bon ordre ; un clic agrandit avec le texte
  const json = await (await fetch(SITE + "publicite.php")).json();
  assert.deepEqual(json.photos.map((m) => [m.titre, m.texte]), [["À l'atelier", "Lima Bamba au travail, à l'atelier."], ["Vernissage", "Les nouvelles toiles présentées au public.\nEntrée libre."]]);
  const p = await ctx.newPage();
  const erreurs = [];
  p.on("pageerror", (e) => erreurs.push(e.message));
  await p.goto(SITE);
  await p.waitForSelector("#pub .bandeau-groupe:not(.copie) .vignette");
  await p.hover("#pub .bandeau-titre");
  const v = p.locator("#pub .bandeau-groupe:not(.copie) .vignette img");
  assert.ok((await v.count()) >= 2);
  const taille = await v.last().boundingBox();
  assert.ok(taille.width <= 40 && taille.height <= 40, "photo petite dans la barre de l'affiche");
  // Les deux dernières vignettes sont les photos de l'affiche (la première est la publicité principale).
  const n = await p.locator("#pub .bandeau-groupe:not(.copie) .vignette").count();
  await p.locator("#pub .bandeau-groupe:not(.copie) .vignette").nth(n - 2).evaluate((e) => e.click());
  await p.waitForSelector("#media[open]");
  assert.equal(await p.textContent("#media-texte h3"), "À l'atelier");
  assert.equal(await p.textContent("#media-texte p"), "Lima Bamba au travail, à l'atelier.");
  const grand = await p.locator("#media-cadre img").boundingBox();
  assert.ok(grand.height > 300, "agrandie au clic");
  await p.click("#media-suiv");
  await p.waitForFunction(() => document.querySelector("#media-texte h3")?.textContent === "Vernissage");
  assert.equal(await p.textContent("#media-texte p"), "Les nouvelles toiles présentées au public.\nEntrée libre.");
  assert.deepEqual(erreurs, []);
  await p.close();

  // Supprimer les deux photos efface les fichiers
  for (let i = 0; i < 2; i++) {
    await page.locator(".affiche-ligne").first().locator("button", { hasText: "Supprimer" }).click();
    assert.match(await flash(), /retirée de l'affiche/);
  }
  assert.deepEqual(fichiersAffiche(), []);

  // Un simple texte (sans photo), puis une vidéo : eux aussi passent dans la barre et s'agrandissent au clic.
  await page.goto(ADMIN + "?page=publicite");
  await page.fill("#affiche-titre", "Atelier ouvert");
  await page.fill("#affiche-description", "Visites sur rendez-vous.");
  await page.click("text=Ajouter à l'affiche");
  assert.match(await flash(), /ajouté à l'affiche/);
  await page.setInputFiles("#affiche-fichier", await videoDeTest());
  assert.ok(await page.isVisible("#affiche-apercu-video"), "aperçu de la vidéo avant envoi");
  await page.fill("#affiche-titre", "En vidéo");
  await page.click("text=Ajouter à l'affiche");
  assert.match(await flash(), /ajouté à l'affiche/);
  const j2 = await (await fetch(SITE + "publicite.php")).json();
  assert.deepEqual(j2.photos.map((m) => [m.titre, m.photo === "", m.video === ""]), [["Atelier ouvert", true, true], ["En vidéo", true, false]]);
  assert.match(j2.photos[1].video, /^img\/pub\/affiche-[a-f0-9]{12}\.webm$/);
  const p2 = await ctx.newPage();
  await p2.goto(SITE);
  await p2.waitForSelector("#pub .bandeau-groupe:not(.copie) .vignette.seul-texte");
  await p2.locator("#pub .bandeau-groupe:not(.copie) .vignette.seul-texte").evaluate((e) => e.click());
  await p2.waitForSelector("#media[open].seul-texte");
  assert.equal(await p2.textContent("#media-texte h3"), "Atelier ouvert");
  await p2.click("#media-suiv");
  await p2.waitForSelector("#media[open] #media-cadre video");
  await p2.close();
  for (let i = 0; i < 2; i++) {
    await page.locator(".affiche-ligne").first().locator("button", { hasText: "Supprimer" }).click();
    assert.match(await flash(), /retirée de l'affiche/);
  }
  assert.deepEqual(fichiersAffiche(), []);
});

test("affiche : photo, vidéo, texte et lien ensemble dans un même élément ; le lien s'ouvre au clic", async () => {
  await page.goto(ADMIN + "?page=publicite");
  // Un lien qui n'est pas une adresse web est refusé.
  await page.fill("#affiche-titre", "Piège");
  await page.fill("#affiche-lien", "javascript:alert(1)");
  await page.evaluate(() => document.getElementById("form-affiche").noValidate = true);
  await page.click("text=Ajouter à l'affiche");
  assert.match(await page.textContent(".flash.err"), /lien n'est pas valable/);
  assert.equal(sql("SELECT COUNT(*) FROM publicite_photos").trim(), "0");
  await page.goto(ADMIN + "?page=publicite");
  await page.setInputFiles("#affiche-fichier", PHOTO);
  await page.setInputFiles("#affiche-video", await videoDeTest());
  await page.fill("#affiche-titre", "Vernissage");
  await page.fill("#affiche-description", "Photos et film de la soirée.");
  await page.fill("#affiche-lien", "www.exemple.com/vernissage");
  await page.click("text=Ajouter à l'affiche");
  assert.match(await flash(), /ajouté à l'affiche/);
  const j = await (await fetch(SITE + "publicite.php")).json();
  const m = j.photos[0];
  assert.match(m.photo, /^img\/pub\/affiche-[a-f0-9]{8}\.jpg$/);
  assert.match(m.video, /^img\/pub\/affiche-[a-f0-9]{12}\.webm$/);
  assert.deepEqual([m.titre, m.texte, m.lien], ["Vernissage", "Photos et film de la soirée.", "https://www.exemple.com/vernissage"]);
  // Le lien se modifie dans la liste.
  const ligne = page.locator(".affiche-ligne").first();
  await ligne.locator("input[name=lien]").fill("https://www.exemple.com/soiree");
  await ligne.locator("button", { hasText: "Enregistrer le texte" }).click();
  assert.match(await flash(), /enregistré/);
  // Sur le site : la photo, la vidéo (avec son badge qui clignote) et le lien, ensemble.
  const p = await ctx.newPage();
  const erreurs = [];
  p.on("pageerror", (e) => erreurs.push(e.message));
  await p.goto(SITE);
  const g = "#pub .bandeau-groupe:not(.copie)";
  await p.waitForSelector(g + " .vignette-badge");
  const b = p.locator(g + " .vignette").last();
  assert.equal(await b.locator("img").count(), 1, "la photo");
  assert.equal(await b.locator("video").count(), 1, "la vidéo");
  assert.notEqual(await p.locator(g + " .vignette-badge").first().evaluate((e) => getComputedStyle(e).animationName), "none", "le badge Vidéo clignote");
  assert.notEqual(await p.locator("#pub .bandeau-titre").evaluate((e) => getComputedStyle(e).animationName), "none", "« À l'affiche » clignote");
  const a = p.locator(g + " a.bandeau-lien").last();
  assert.equal(await a.getAttribute("href"), "https://www.exemple.com/soiree");
  assert.equal(await a.getAttribute("target"), "_blank");
  await b.evaluate((e) => e.click());
  await p.waitForSelector("#media[open] #media-cadre.double video");
  assert.equal(await p.locator("#media-cadre img").count(), 1);
  assert.equal(await p.getAttribute("#media-texte a.media-lien", "href"), "https://www.exemple.com/soiree");
  assert.deepEqual(erreurs, []);
  await p.close();
  await page.goto(ADMIN + "?page=publicite");
  await page.locator(".affiche-ligne").first().locator("button", { hasText: "Supprimer" }).click();
  assert.match(await flash(), /retirée de l'affiche/);
  assert.deepEqual(fichiersAffiche(), [], "photo et vidéo effacées");
});

test("masquer la publicité la retire du site, puis supprimer efface aussi la photo et la vidéo", async () => {
  await page.goto(ADMIN + "?page=publicite");
  await page.uncheck("input[name=actif]");
  await page.click("text=Enregistrer la publicité");
  assert.match(await flash(), /masquée/);
  assert.equal((await pubDuSite()).visible, false);
  assert.deepEqual(await (await fetch(SITE + "publicite.php")).json(), { actif: false });
  await page.click("text=Supprimer la publicité");
  assert.match(await flash(), /supprimée/);
  assert.deepEqual(fichiersPub(), []);
  assert.equal(sql("SELECT COUNT(*) FROM publicite").trim(), "0");
});

// ---------- L'univers de l'artiste : photos et vidéos en miniatures sur l'accueil ----------
const fichiersUnivers = () => (existsSync(join(RACINE_SITE, "img", "univers")) ? readdirSync(join(RACINE_SITE, "img", "univers")).filter((f) => f !== ".htaccess") : []);
async function universDuSite() {
  const p = await ctx.newPage();
  const erreurs = [];
  p.on("pageerror", (e) => erreurs.push(e.message));
  await p.goto(SITE);
  await p.waitForSelector("article.work");
  await p.waitForTimeout(400);
  const minis = await p.$$eval("#h-univers .mini", (l) => l.map((b) => ({ video: b.classList.contains("video"), src: b.querySelector("img,video")?.getAttribute("src") || "", label: b.getAttribute("aria-label") })));
  return { p, minis, erreurs };
}

test("univers : sans ajout, seul le portrait de l'artiste est en miniature ; un clic l'agrandit", async () => {
  sql("DELETE FROM univers");
  const { p, minis, erreurs } = await universDuSite();
  assert.deepEqual(minis.map((m) => m.src), ["img/artiste.jpg"]);
  assert.equal(await p.locator("#art-univers").isVisible(), false, "rien d'autre que le portrait : pas de vignettes en plus");
  await p.locator("#h-univers .mini").evaluate((e) => e.click());
  assert.equal(await p.locator("#media[open]").count(), 1, "la photo s'ouvre en grand");
  assert.equal(await p.getAttribute("#media-cadre img", "src"), "img/artiste.jpg");
  await p.keyboard.press("Escape");
  assert.equal(await p.locator("#media[open]").count(), 0);
  assert.deepEqual(erreurs, []);
  await p.close();
});

test("univers : ajout d'une photo et d'une vidéo, ordre, refus d'un faux fichier, puis suppression", async () => {
  const avant = fichiersUnivers();
  await page.goto(ADMIN + "?page=univers");
  assert.match(await page.textContent("h1"), /L'univers de l'artiste/);
  // Une photo avec sa légende
  await page.setInputFiles("#univers-fichier", PHOTO);
  assert.ok(await page.isVisible("#univers-apercu-photo"), "aperçu avant envoi");
  await page.fill("#univers-titre", "À l'atelier");
  await page.click("text=Ajouter à l'univers");
  assert.match(await flash(), /La photo est ajoutée/);
  // Une vidéo
  await page.setInputFiles("#univers-fichier", await videoDeTest());
  assert.ok(await page.isVisible("#univers-apercu-video"));
  await page.fill("#univers-titre", "Le geste");
  await page.click("text=Ajouter à l'univers");
  assert.match(await flash(), /La vidéo est ajoutée/);
  // Un faux fichier est refusé
  const faux = join(tmp, "piege-univers.mp4");
  writeFileSync(faux, "<?php echo 'pirate'; ?>");
  await page.setInputFiles("#univers-fichier", faux);
  await page.click("text=Ajouter à l'univers");
  assert.match(await page.textContent(".flash.err"), /Format non accepté/);
  assert.equal(fichiersUnivers().length, avant.length + 2, "seuls les 2 vrais fichiers sont gardés");
  // Sur le site : portrait, photo, puis vidéo
  let s = await universDuSite();
  assert.equal(s.minis.length, 3);
  assert.equal(s.minis[0].src, "img/artiste.jpg");
  assert.match(s.minis[1].src, /^img\/univers\/univers-[a-f0-9]{8}\.jpg$/);
  assert.equal(s.minis[2].video, true);
  assert.match(s.minis[2].src, /^img\/univers\/univers-[a-f0-9]{12}\.webm#t=0\.5$/);
  await s.p.click("#h-univers .mini.video");
  await s.p.waitForSelector("#media-cadre video");
  assert.match(await s.p.textContent("#media-legende"), /Le geste · 3 \/ 3/);
  await s.p.click("#media-prec");
  await s.p.waitForSelector("#media-cadre img");
  assert.match(await s.p.textContent("#media-legende"), /À l'atelier · 2 \/ 3/);
  assert.deepEqual(s.erreurs, []);
  await s.p.close();
  // Changer l'ordre : la vidéo passe devant la photo
  await page.goto(ADMIN + "?page=univers");
  await page.locator(".univers-liste .ligne").nth(1).locator("button[value=univers_monter]").click();
  await page.waitForLoadState();
  assert.equal(await page.locator(".univers-liste .ligne h2").first().textContent(), "Le geste");
  s = await universDuSite();
  assert.equal(s.minis[1].video, true, "la vidéo est maintenant juste après le portrait");
  await s.p.close();
  // Supprimer efface le fichier
  for (let i = 0; i < 2; i++) {
    await page.goto(ADMIN + "?page=univers");
    await page.locator(".univers-liste button[value=univers_supprimer]").first().click();
    assert.match(await flash(), /retiré du site/);
  }
  assert.deepEqual(fichiersUnivers(), avant);
  assert.equal(sql("SELECT COUNT(*) FROM univers").trim(), "0");
  assert.deepEqual(await (await fetch(SITE + "univers.php")).json(), []);
});

test("univers : la page est réservée à l'artiste et le dossier n'exécute aucun script", async () => {
  const visiteur = await navigateur.newContext();
  const v = await visiteur.newPage();
  await v.goto(ADMIN + "?page=univers");
  assert.ok(await v.isVisible("input[name=mot_de_passe]"), "connexion demandée");
  await visiteur.close();
  assert.match(readFileSync(join(RACINE_SITE, "img", "univers", ".htaccess"), "utf8"), /RemoveHandler \.php/);
});

test("se déconnecter ferme l'accès", async () => {
  await page.goto(ADMIN);
  await page.click("text=Se déconnecter");
  assert.match(await flash(), /déconnecté/);
  await page.goto(ADMIN + "?page=formulaire");
  assert.ok(await page.isVisible("input[name=mot_de_passe]"));
});
