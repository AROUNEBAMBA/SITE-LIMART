// Tests complets du site et du back-end PHP + MySQL, dans les mêmes conditions que chez Hostinger.
// Les e-mails sont capturés par un faux serveur local : rien n'est envoyé à Gmail.
import { test, before, after, beforeEach } from "node:test";
import assert from "node:assert/strict";
import { existsSync, readFileSync } from "node:fs";
import { join } from "node:path";
import { SMTPServer } from "smtp-server";
import { simpleParser } from "mailparser";
import { chromium } from "playwright-core";
import { navigateurEnFrancais, demarrer, sql, SITE, reinitialiserCollection, RACINE_SITE } from "../outils/environnement.mjs";

const URL_CONTACT = SITE + "contact.php";
let env, smtp, navigateur;
const recus = [];

function lancerSmtp() {
  smtp = new SMTPServer({
    authOptional: true,
    disabledCommands: ["STARTTLS"],
    onAuth: (a, s, cb) => cb(null, { user: a.username }),
    async onData(stream, session, cb) {
      const m = await simpleParser(stream);
      recus.push({ m, de: session.envelope.mailFrom.address, a: session.envelope.rcptTo.map((r) => r.address), user: session.user });
      cb();
    },
  });
  return new Promise((ok) => smtp.listen(2526, "127.0.0.1", ok));
}

before(async () => {
  await lancerSmtp();
  env = await demarrer({ config: "config.test.php" });
  reinitialiserCollection();
  const exe = ["C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe", "C:/Program Files/Google/Chrome/Application/chrome.exe"].find(existsSync);
  // WebGL logiciel : la salle d'exposition 3D s'affiche aussi sans carte graphique.
  navigateur = navigateurEnFrancais(await chromium.launch({ executablePath: exe, headless: true, args: ["--enable-unsafe-swiftshader", "--use-angle=swiftshader"] }));
});

after(async () => {
  await navigateur?.close();
  env?.arreter();
  await new Promise((ok) => (smtp ? smtp.close(ok) : ok()));
});

beforeEach(() => {
  recus.length = 0;
  try { sql("DELETE FROM demandes"); } catch { /* la table sera créée au premier envoi */ }
});

const envoyer = (champs, entetes = {}) =>
  fetch(URL_CONTACT, { method: "POST", body: new URLSearchParams(champs), headers: entetes });

const demande = (plus = {}) => ({
  nom: "Claire Martin", email: "claire@example.com", tel: "06 11 22 33 44",
  oeuvre: "Dame Soul", msg: "Bonjour,\nje souhaite acquérir Dame Soul.", site_web: "", ...plus,
});

const lignes = () => sql("SELECT id, nom, email, telephone, oeuvre, statut, IFNULL(erreur,'') FROM demandes ORDER BY id").replace(/\r?\n$/, "").split(/\r?\n/).filter(Boolean).map((l) => l.split("\t"));

/* ---------- Back-end : cas normaux ---------- */

test("une demande valide est enregistrée en base ET envoyée par e-mail", async () => {
  const r = await envoyer(demande());
  const d = await r.json();
  assert.equal(r.status, 200);
  assert.equal(d.ok, true);
  assert.match(d.message, /bien été envoyée/);

  const [l] = lignes();
  assert.deepEqual(l.slice(1), ["Claire Martin", "claire@example.com", "06 11 22 33 44", "Dame Soul", "envoyee", ""]);

  assert.equal(recus.length, 1);
  const { m, de, a, user } = recus[0];
  assert.deepEqual(a, ["contactlimart@gmail.com"]);
  assert.equal(de, "contact@limart.test");
  assert.equal(user, "contact@limart.test", "authentification SMTP faite");
  assert.equal(m.subject, "Nouvelle demande LIMART : Dame Soul (Claire Martin)");
  assert.equal(m.replyTo.value[0].address, "claire@example.com");
  assert.equal(m.replyTo.value[0].name, "Claire Martin");
  for (const v of ["Claire Martin", "claire@example.com", "06 11 22 33 44", "Dame Soul", "je souhaite acquérir Dame Soul.", `n° ${l[0]}`]) {
    assert.ok(m.text.includes(v), `texte : ${v}`);
    assert.ok(m.html.includes(v), `html : ${v}`);
  }
});

test("téléphone, œuvre et message facultatifs", async () => {
  const r = await envoyer(demande({ tel: "", oeuvre: "Choisir une œuvre", msg: "" }));
  assert.equal(r.status, 200);
  const { m } = recus[0];
  assert.ok(m.text.includes("Téléphone : non indiqué"));
  assert.ok(m.text.includes("(aucun message)"));
  assert.equal(m.subject, "Nouvelle demande LIMART : Non précisée (Claire Martin)");
});

test("accents, émojis et caractères spéciaux conservés", async () => {
  const nom = "Zoé Lefèvre-Ñúñez 🎨";
  await envoyer(demande({ nom, msg: "Œuvre « Libertas » : 190 000 € ?" }));
  assert.equal(lignes()[0][1], nom);
  assert.ok(recus[0].m.subject.includes(nom));
  assert.ok(recus[0].m.text.includes("Œuvre « Libertas » : 190 000 € ?"));
});

/* ---------- Back-end : refus ---------- */

for (const [cas, champs, code] of [
  ["nom manquant", { nom: "" }, 422],
  ["e-mail manquant", { email: "" }, 422],
  ["e-mail invalide", { email: "pas-un-email" }, 422],
  ["téléphone invalide", { tel: "appelez-moi" }, 422],
  ["message trop long", { msg: "x".repeat(5001) }, 422],
  ["nom trop long", { nom: "x".repeat(121) }, 422],
]) {
  test(`refus : ${cas}`, async () => {
    const r = await envoyer(demande(champs));
    assert.equal(r.status, code);
    assert.equal((await r.json()).ok, false);
    assert.equal(recus.length, 0);
    assert.equal(lignes().length, 0);
  });
}

test("refus : accès direct sans formulaire (GET)", async () => {
  assert.equal((await fetch(URL_CONTACT)).status, 405);
});

test("refus : envoi depuis un autre site", async () => {
  const r = await envoyer(demande(), { Origin: "https://site-pirate.example" });
  assert.equal(r.status, 403);
  assert.equal(recus.length, 0);
});

test("piège à robots : réponse polie mais rien n'est enregistré ni envoyé", async () => {
  const r = await envoyer(demande({ site_web: "http://spam.example" }));
  assert.equal(r.status, 200);
  assert.equal(recus.length, 0);
  assert.equal(lignes().length, 0);
});

test("anti-spam : au-delà de 5 demandes en 10 minutes, refus", async () => {
  for (let i = 0; i < 5; i++) assert.equal((await envoyer(demande())).status, 200);
  const r = await envoyer(demande());
  assert.equal(r.status, 429);
  assert.equal(lignes().length, 5);
});

/* ---------- Back-end : sécurité ---------- */

test("injection d'en-têtes e-mail impossible (Bcc caché)", async () => {
  await envoyer(demande({ nom: "Claire\r\nBcc: pirate@example.com", oeuvre: "Libertas\nX-Pirate: 1" }));
  const { m, a } = recus[0];
  assert.deepEqual(a, ["contactlimart@gmail.com"]);
  assert.equal(m.bcc, undefined);
  assert.equal(m.headers.get("x-pirate"), undefined);
});

test("code HTML d'un visiteur neutralisé dans l'e-mail", async () => {
  await envoyer(demande({ nom: "<script>alert(1)</script>", msg: '<img src=x onerror="alert(1)">' }));
  const { html } = recus[0].m;
  assert.ok(!html.includes("<script>"));
  assert.ok(!html.includes("<img"));
  assert.ok(html.includes("&lt;script&gt;"));
});

test("injection SQL impossible (texte enregistré tel quel)", async () => {
  const nom = "Robert'); DROP TABLE demandes;--";
  assert.equal((await envoyer(demande({ nom }))).status, 200);
  assert.equal(lignes()[0][1], nom);
});

test("e-mail en panne : la demande est quand même gardée en base (statut erreur)", async () => {
  await new Promise((ok) => smtp.close(ok));
  try {
    const r = await envoyer(demande());
    assert.equal(r.status, 200);
    const [l] = lignes();
    assert.equal(l[5], "erreur");
    assert.match(l[6], /SMTP/);
  } finally {
    await lancerSmtp();
  }
});

/* ---------- Site dans un vrai navigateur ---------- */

test("le site s'affiche : 8 œuvres, toutes les images, aucune erreur", async () => {
  const page = await navigateur.newPage();
  const erreurs = [];
  page.on("pageerror", (e) => erreurs.push(e.message));
  await page.goto(SITE);
  await page.waitForSelector("article.work");
  assert.equal(await page.locator("article.work").count(), 8);
  assert.equal(await page.textContent("#col-compte"), "Huit œuvres originales. Huit pièces uniques.");
  assert.equal(await page.locator("#oeuvre option").count(), 10, "choisir + 7 œuvres en vente (Souverain est vendu) + Commande + Simple message");
  assert.ok(!(await page.$$eval("#oeuvre option", (l) => l.map((o) => o.textContent))).includes("Souverain"), "une œuvre vendue ne se commande plus");
  const prix = await page.$$eval("article.work", (l) => l.map((a) => [a.querySelector("h3").textContent, a.querySelector(".price")?.textContent]));
  assert.deepEqual(prix, [["Souverain", "56 000 €"], ["Dame Soul", "190 000 €"], ["Éjecteur de conscience", "166 000 €"], ["Libertas", "190 000 €"], ["Trône Kemro", "137 000 €"], ["L'Ainsi et l'avant", "86 550 €"], ["Les totalités", "145 999 €"], ["Solide gloire", "201 000 €"]], "chaque œuvre affiche son prix");
  for (const src of await page.$$eval("img[src^='img/']", (l) => l.map((i) => i.getAttribute("src")))) {
    assert.equal((await page.request.get(SITE + src)).status(), 200, src);
  }
  assert.deepEqual(erreurs, []);
  await page.close();
});

test("Souverain est en tête et vendu ; les autres œuvres sont en vente", async () => {
  const page = await navigateur.newPage();
  await page.goto(SITE);
  await page.waitForSelector("article.work");
  const etats = await page.$$eval("article.work", (l) => l.map((a) => [a.id, a.querySelector(".vente").textContent, a.querySelector(".btn").textContent]));
  assert.deepEqual(etats[0], ["souverain", "Vendu", "Commander une œuvre sur mesure"]);
  for (const e of etats.slice(1)) assert.deepEqual(e.slice(1), ["En vente", "Acquérir cette œuvre"], e[0]);
  assert.equal(await page.getAttribute("#souverain img", "src"), "img/souverain.jpg");
  // Tri façon boutique : toutes, disponibles, vendues.
  assert.deepEqual(await page.$$eval("#filtres button", (l) => l.map((b) => b.textContent)), ["Toutes8", "Disponibles7", "Vendues1"]);
  await page.click('#filtres [data-filtre="vendu"]');
  assert.deepEqual(await page.$$eval("#works .work:not([hidden])", (l) => l.map((a) => a.id)), ["souverain"]);
  await page.click('#filtres [data-filtre="dispo"]');
  assert.equal(await page.locator("#works .work:not([hidden])").count(), 7);
  await page.click('#filtres [data-filtre="tout"]');
  assert.equal(await page.locator("#works .work:not([hidden])").count(), 8);
  assert.equal(await page.evaluate(() => getComputedStyle(document.querySelector('#f button[type="submit"]')).backgroundColor), "rgb(193, 18, 31)", "« Envoyer la demande » en rouge");
  assert.equal(await page.evaluate(() => getComputedStyle(document.querySelector(".menu-scene")).backgroundColor), "rgb(251, 250, 247)", "menu sur fond blanc");
  await page.locator('#souverain a[data-oeuvre="Commande"]').click();
  assert.equal(await page.inputValue("#oeuvre"), "Commande");
  await page.close();
});

test("première page : la salle d'exposition en 3D (couloir en relief qui suit la souris), puis la collection", async () => {
  const page = await navigateur.newPage({ viewport: { width: 1440, height: 900 } });
  const erreurs = [];
  page.on("pageerror", (e) => erreurs.push(e.message));
  await page.goto(SITE + "?visite=100"); // (la visite seule attend : la vue d'ensemble reste affichée pendant la vérification)
  await page.waitForSelector("article.work");
  const hero = await page.locator("#accueil").boundingBox();
  assert.ok(hero.y < 60 && hero.height >= 800, "la salle 3D occupe le premier écran");
  assert.match(await page.textContent("#salle-titre"), /La salle d'exposition/);
  assert.ok(await page.evaluate(() => !!document.getElementById("salle-titre").closest("[data-salle]")), "tout le panneau fait entrer dans la salle");
  assert.ok(await page.locator("#couloir img.toile").count() >= 8, "les œuvres circulent sur les murs du couloir");
  assert.equal(await page.locator("#scene, #h-img").count(), 0, "l'ancienne page des tableaux qui défilent est retirée");
  // À l'ouverture : la vue d'ensemble de la salle, immobile (même quand la souris passe dessus).
  assert.match(await page.textContent("#salle-indice"), /8 œuvres/);
  const vue = () => page.evaluate(() => document.querySelector(".couloir-mouv").style.transform);
  const avant = await vue();
  const ap = await page.locator(".salle-apercu").boundingBox();
  await page.mouse.move(ap.x + ap.width * 0.9, ap.y + ap.height * 0.3);
  await page.mouse.move(ap.x + ap.width * 0.95, ap.y + ap.height * 0.25);
  await page.waitForTimeout(3000);
  assert.equal(await vue(), avant, "la vue d'ensemble reste immobile");
  assert.match(await page.textContent("#salle-indice"), /8 œuvres/);
  await page.click("#accueil a[href='#collection']");
  await page.waitForFunction(() => Math.abs(document.getElementById("collection").getBoundingClientRect().top) < 60);
  assert.deepEqual(erreurs, []);
  await page.close();
});

test("la visionneuse plein écran (dialog) s'ouvre et se ferme proprement", async () => {
  const page = await navigateur.newPage();
  await page.goto(SITE);
  await page.waitForSelector("article.work");
  await page.locator('#solide-gloire button[data-zoom]').click();
  assert.equal(await page.locator('#lb[open]').count(), 1);
  assert.equal(await page.getAttribute('#lb img', 'src'), 'img/solide-gloire.jpg');
  await page.keyboard.press('Escape');
  assert.equal(await page.locator('#lb[open]').count(), 0);
  await page.close();
});

test("« Acquérir cette œuvre » pré-remplit l'œuvre ; « Faire une demande » choisit Commande", async () => {
  const page = await navigateur.newPage();
  await page.goto(SITE);
  await page.locator('a[data-oeuvre="Trône Kemro"]').click();
  assert.equal(await page.inputValue("#oeuvre"), "Trône Kemro");
  await page.locator('#commandes a[data-oeuvre="Commande"]').click();
  assert.equal(await page.inputValue("#oeuvre"), "Commande");
  await page.close();
});

test("WhatsApp : un bouton par œuvre avec son nom, dans la visionneuse, sur l'accueil, et le rond vert toujours visible", async () => {
  const page = await navigateur.newPage();
  await page.goto(SITE);
  await page.waitForSelector("article.work");
  const texte = async (sel) => new URL(await page.getAttribute(sel, "href")).searchParams.get("text");
  const cartes = await page.locator("#works .btn.wa").count();
  assert.equal(cartes, await page.locator("#works article.work").count(), "un bouton WhatsApp par œuvre");
  for (const a of await page.locator("#works .btn.wa").all()) {
    const u = new URL(await a.getAttribute("href"));
    assert.equal(u.origin + u.pathname, "https://wa.me/33617860212");
    assert.equal(await a.getAttribute("target"), "_blank");
  }
  assert.match(await texte('#works .btn.wa[data-wa="Trône Kemro"]'), /acquérir l'œuvre « Trône Kemro » de Lima Bamba/);
  assert.match(await texte('#works .btn.wa[data-wa="Souverain"]'), /« Souverain ».*vendue.*sur mesure/);
  await page.locator('#works .zoom-btn[data-title="Libertas"]').click();
  await page.waitForSelector("#lb[open]");
  assert.match(await texte("#lb-panneau .btn.wa"), /« Libertas »/, "visionneuse");
  await page.keyboard.press("Escape");
  const rond = page.locator("#bouton-wa");
  assert.equal(await rond.isVisible(), true);
  assert.match(await texte("#bouton-wa"), /site LIMART/);
  const [v, m] = await Promise.all([rond.boundingBox(), page.locator("#bouton-message").boundingBox()]);
  assert.ok(v.y + v.height <= m.y, "le rond vert est au-dessus du bouton rouge");
  assert.match(await texte('#works .btn.wa[data-wa="Trône Kemro"]'), /https:\/\/limabamba-limart\.com\/oeuvre\.php\?id=trone-kemro/, "lien avec la photo");
  await page.close();
});

test("WhatsApp : la fenêtre demande nom et e-mail, puis le message part avec l'œuvre, le lien photo, le nom et l'e-mail", async () => {
  const page = await navigateur.newPage();
  await page.goto(SITE);
  await page.waitForSelector("article.work");
  await page.evaluate(() => { window.__wa = []; window.open = (u) => { window.__wa.push(u); return null; }; });
  await page.locator('#works .btn.wa[data-wa="Trône Kemro"]').click();
  await page.waitForSelector("#wa-fenetre[open]");
  assert.match(await page.textContent("#wa-sujet"), /« Trône Kemro »/);
  assert.match(await page.getAttribute("#wa-photo", "src"), /trone-kemro/);
  await page.click("#wa-form button[type=submit]");
  assert.equal(await page.isVisible("#wa-erreur"), true, "nom obligatoire");
  await page.fill("#wa-nom", "Claire Martin");
  await page.fill("#wa-email", "pas-un-mail");
  await page.click("#wa-form button[type=submit]");
  assert.match(await page.textContent("#wa-erreur"), /e-mail valide/);
  assert.equal((await page.evaluate(() => window.__wa)).length, 0, "rien n'est ouvert tant que ce n'est pas rempli");
  await page.fill("#wa-email", "claire@example.com");
  await page.click("#wa-form button[type=submit]");
  const [url] = await page.evaluate(() => window.__wa);
  const u = new URL(url);
  assert.equal(u.origin + u.pathname, "https://wa.me/33617860212");
  const t = u.searchParams.get("text");
  assert.match(t, /acquérir l'œuvre « Trône Kemro »/);
  assert.match(t, /https:\/\/limabamba-limart\.com\/oeuvre\.php\?id=trone-kemro/);
  assert.match(t, /Nom : Claire Martin\nE-mail : claire@example\.com$/);
  assert.equal(await page.isVisible("#wa-fenetre"), false, "la fenêtre se referme");
  // Le rond vert : même fenêtre, nom et e-mail gardés.
  await page.click("#bouton-wa");
  await page.waitForSelector("#wa-fenetre[open]");
  assert.equal(await page.inputValue("#wa-nom"), "Claire Martin");
  await page.click("#wa-form button[type=submit]");
  const g = new URL((await page.evaluate(() => window.__wa))[1]).searchParams.get("text");
  assert.match(g, /^Bonjour, je vous contacte depuis le site LIMART\.\n\nNom : Claire Martin\nE-mail : claire@example\.com$/);
  await page.close();
});

test("page de partage d'une œuvre : aperçu WhatsApp avec la photo, puis retour à l'œuvre sur le site", async () => {
  const r = await fetch(SITE + "oeuvre.php?id=trone-kemro", { redirect: "manual" });
  assert.equal(r.status, 200);
  const html = await r.text();
  assert.match(html, /<meta property="og:title" content="Trône Kemro · Lima Bamba · LIMART Galerie">/);
  assert.match(html, /<meta property="og:image" content="http:\/\/[^"]+\/img\/trone-kemro\.jpg">/);
  assert.match(html, /url=http:\/\/[^"]+\/#trone-kemro/);
  const page = await navigateur.newPage();
  await page.goto(SITE + "oeuvre.php?id=trone-kemro");
  await page.waitForURL(/#trone-kemro$/);
  await page.waitForSelector("article.work");
  await page.close();
  const inconnu = await fetch(SITE + "oeuvre.php?id=%3Cscript%3E");
  assert.equal(inconnu.status, 404);
  assert.doesNotMatch(await inconnu.text(), /<script>alert|%3Cscript/i);
});

test("référencement Google : titre, description, mots-clés, fiche de l'artiste et de la galerie", async () => {
  const html = readFileSync(join(RACINE_SITE, "index.html"), "utf8");
  assert.match(html, /<title>Lima Bamba, contemporary painter · LIMART, online art gallery · Original paintings<\/title>/);
  assert.match(html, /<html lang="en">/, "le site est d'abord en anglais");
  for (const l of ["fr", "es"]) assert.match(html, new RegExp(`<link rel="alternate" hreflang="${l}" href="https://limabamba-limart.com/\\?lang=${l}">`), "version " + l + " déclarée à Google");
  const mots = html.match(/<meta name="keywords" content="([^"]+)">/)[1];
  for (const m of ["artiste peintre", "peinture en ligne", "galerie d'art en ligne", "acheter un tableau", "peinture contemporaine", "tableau abstrait"]) assert.ok(mots.includes(m), m);
  const ld = JSON.parse(html.match(/<script type="application\/ld\+json">(.+?)<\/script>/)[1]);
  const types = ld["@graph"].map((x) => x["@type"]);
  assert.deepEqual(types, ["ArtGallery", "Person", "WebSite"]);
  assert.equal(ld["@graph"][1].name, "Lima Bamba");
  const page = await navigateur.newPage();
  await page.goto(SITE);
  const texte = await page.textContent("#artiste");
  for (const m of ["artiste peintre contemporaine", "galerie d'art en ligne", "peintures originales", "acheter un tableau en ligne", "peinture contemporaine"]) assert.ok(texte.includes(m), "texte de l'artiste : " + m);
  await page.close();
});

test("menu « trois traits » à droite, logo à gauche, sur ordinateur aussi ; ouverture en 3D ; bas de page sur une ligne", async () => {
  const page = await navigateur.newPage({ viewport: { width: 1440, height: 900 } });
  await page.goto(SITE);
  await page.waitForSelector("article.work");
  assert.ok((await page.locator("header").boundingBox()).height <= 50, "barre de menu fine");
  const pied = await page.locator("footer").boundingBox();
  assert.ok(pied.height <= 70, "bas de page sur une seule ligne (" + pied.height + ")");
  const ea = await page.locator("footer .admin-link[href='admin/']").boundingBox();
  assert.ok(ea.x > 1100 && Math.abs(ea.y - pied.y) < 50, "« Espace artiste » petit, sur la ligne, à droite");
  const logo = await page.locator("header .logo").boundingBox(), btn = await page.locator("#menu-btn").boundingBox();
  assert.ok(logo.x < 120, "logo à gauche");
  assert.ok(btn.x + btn.width > 1300, "menu à droite");
  assert.equal(await page.locator("#menu").isVisible(), false, "liens cachés tant que le menu est fermé");
  await page.click("#menu-btn");
  await page.waitForTimeout(1600);
  assert.equal(await page.locator("#menu .menu-liens a").first().isVisible(), true);
  const lien = await page.locator("#menu .menu-liens a").first().boundingBox();
  assert.ok(lien.x > 900, "le menu s'ouvre à droite");
  assert.ok(lien.height <= 48, "options du menu petites (" + lien.height + ")");
  assert.equal(await page.evaluate(() => getComputedStyle(document.getElementById("menu")).perspective), "1600px", "scène en 3D");
  await page.keyboard.press("Escape");
  assert.equal(await page.getAttribute("#menu-btn", "aria-expanded"), "false");
  await page.close();
});

test("première page : elle reste à l'écran ; on parcourt toutes les œuvres en glissant ou avec les flèches ; la visite avance seule", async () => {
  let page = await navigateur.newPage({ viewport: { width: 1280, height: 800 } });
  await page.route("**/publicite.php", (r) => r.fulfill({ json: { actif: false } }));
  await page.goto(SITE + "?visite=0.3");
  await page.waitForSelector("article.work");
  assert.equal(await page.locator("#couloir img.toile").count(), 8, "toutes les œuvres sont accrochées dans la salle");
  // Sans geste, la salle se visite seule, et la page ne descend pas.
  await page.waitForFunction(() => /\d+ \/ 8/.test(document.getElementById("salle-indice").textContent), null, { timeout: 20000 });
  assert.equal(await page.evaluate(() => scrollY), 0, "la première page reste à l'écran");
  const t = await page.$$eval("#couloir img.toile", (l) => l.map((i) => i.style.transform));
  await page.waitForTimeout(1500);
  assert.deepEqual(await page.$$eval("#couloir img.toile", (l) => l.map((i) => i.style.transform)), t, "les tableaux restent immobiles au mur");
  await page.close();
  // Glisser vers la gauche : on va d'œuvre en œuvre ; ce glissé n'ouvre pas la salle 3D.
  page = await navigateur.newPage({ viewport: { width: 1280, height: 800 } });
  await page.goto(SITE + "?visite=100"); // (la visite seule attend longtemps : elle ne gêne pas)
  await page.waitForSelector("article.work");
  await page.mouse.move(900, 400); await page.mouse.down(); await page.mouse.move(400, 410, { steps: 10 }); await page.mouse.up();
  await page.waitForFunction(() => /\d+ \/ 8/.test(document.getElementById("salle-indice").textContent), null, { timeout: 30000 });
  assert.equal(await page.evaluate(() => document.getElementById("salle3d").open), false, "un glissé n'ouvre pas la salle 3D");
  // Les flèches mènent jusqu'à la dernière œuvre.
  for (let k = 0; k < 10; k++) { await page.evaluate(() => document.getElementById("hero-suiv").click()); await page.waitForTimeout(120); }
  await page.waitForFunction(() => /8 \/ 8/.test(document.getElementById("salle-indice").textContent), null, { timeout: 30000 });
  assert.match(await page.textContent("#salle-indice"), /Solide gloire/);
  await page.close();
});

test("l'artiste tient sur un seul écran d'ordinateur ; sur téléphone, « Lire toute la présentation » déplie le texte", async () => {
  for (const [w, h] of [[1920, 1080], [1366, 768], [1280, 720]]) {
    const page = await navigateur.newPage({ viewport: { width: w, height: h } });
    await page.goto(SITE);
    await page.waitForSelector("article.work");
    // Comme un clic sur « L'artiste » dans le menu.
    await page.click("#menu-btn");
    await page.waitForFunction(() => getComputedStyle(document.getElementById("menu")).visibility === "visible");
    await page.click('#menu .menu-liens a[href="#artiste"]');
    await page.waitForFunction(() => Math.abs(document.getElementById("artiste").getBoundingClientRect().top - parseFloat(getComputedStyle(document.documentElement).scrollPaddingTop)) < 2, null, { timeout: 8000 });
    await page.waitForTimeout(400);
    const { haut, bas } = await page.evaluate(() => { const r = document.getElementById("artiste").getBoundingClientRect(); return { haut: r.top, bas: r.bottom }; });
    assert.ok(bas - haut <= h - 40, `${w}×${h} : la présentation tient sous l'en-tête (hauteur ${bas - haut})`);
    assert.ok(await page.locator("#artiste .art-gauche .art-actions a[href='#collection']").isVisible(), "« Découvrir les œuvres » sous la photo");
    assert.ok(bas <= h + 1, `${w}×${h} : toute la présentation est visible (bas à ${bas})`);
    assert.equal(await page.isVisible("#lire-suite"), false);
    await page.close();
  }
  const page = await navigateur.newPage({ viewport: { width: 390, height: 844 } });
  await page.goto(SITE);
  const avant = await page.locator("#artiste-texte").evaluate((e) => e.getBoundingClientRect().height);
  await page.click("#lire-suite");
  const apres = await page.locator("#artiste-texte").evaluate((e) => e.getBoundingClientRect().height);
  assert.ok(apres > avant * 3, "le texte se déplie");
  assert.equal(await page.isVisible("#lire-suite"), false);
  await page.close();
});

test("salle d'exposition 3D : on entre, on passe d'un tableau à l'autre, on ouvre sa fiche, on ressort", async () => {
  const page = await navigateur.newPage({ viewport: { width: 1280, height: 800 } });
  const erreurs = [];
  page.on("pageerror", (e) => erreurs.push(e.message));
  await page.goto(SITE);
  await page.waitForSelector("article.work");
  // L'entrée : un couloir en relief avec les premières œuvres aux murs.
  assert.ok(await page.locator("#couloir img.toile").count() >= 8);
  await page.click("#salle-entrer");
  await page.waitForSelector("#salle3d[open] canvas.salle-canvas");
  assert.equal(await page.isVisible("#salle-erreur"), false, "la 3D s'affiche");
  const titres = await page.$$eval("#works article h3", (l) => l.map((h) => h.textContent));
  const n = titres.length;
  assert.ok(n >= 2);
  assert.ok((await page.textContent("#salle-info")).startsWith("Vue de la salle" + n + " œuvre"));
  // L'image n'est pas vide : la salle est dessinée.
  await page.waitForTimeout(1500);
  const couleurs = await page.locator("canvas.salle-canvas").screenshot().then((b) => new Set(b.subarray(0, 4000)).size);
  assert.ok(couleurs > 20, "la salle est dessinée");
  await page.click("#salle-suiv");
  const info = () => page.textContent("#salle-info");
  assert.ok((await info()).startsWith(titres[0]) && (await info()).endsWith("1 / " + n), JSON.stringify([titres[0], await info()]));
  await page.keyboard.press("ArrowRight");
  assert.ok((await info()).startsWith(titres[1]) && (await info()).endsWith("2 / " + n), await info());
  await page.click("#salle-prec");
  await page.click("#salle-prec");
  assert.ok((await info()).startsWith(titres[n - 1]) && (await info()).endsWith(n + " / " + n), "on fait le tour de la salle : " + (await info()));
  await page.click("#salle-voir");
  await page.waitForSelector("#lb[open]");
  assert.equal(await page.textContent("#lb-panneau h2"), titres[n - 1]);
  const choix = await page.getAttribute("#lb-panneau a[data-choix]", "data-choix");
  // « Acquérir » ferme la fiche et la salle, et mène au formulaire.
  await page.click("#lb-panneau a[data-choix]");
  await page.waitForFunction(() => !document.getElementById("salle3d").open && !document.getElementById("lb").open);
  assert.equal(await page.inputValue("#oeuvre"), choix);
  // On revient, puis on ressort par la croix.
  await page.click("#salle-entrer");
  await page.waitForSelector("#salle3d[open]");
  await page.click("#salle-fermer");
  assert.equal(await page.evaluate(() => document.getElementById("salle3d").open), false);
  assert.deepEqual(erreurs, []);
  await page.close();
});

test("relief 3D : sous la souris, un tableau de la collection s'incline", async () => {
  const page = await navigateur.newPage({ viewport: { width: 1280, height: 800 } });
  await page.goto(SITE);
  await page.waitForSelector("article.work");
  const cadre = page.locator("#works .cadre").first();
  await cadre.scrollIntoViewIfNeeded();
  const b = await cadre.boundingBox();
  await page.mouse.move(b.x + b.width * 0.9, b.y + b.height * 0.2);
  await page.mouse.move(b.x + b.width * 0.92, b.y + b.height * 0.15);
  await page.waitForTimeout(400);
  const t = await cadre.evaluate((e) => ({ ry: e.style.getPropertyValue("--ry"), m: getComputedStyle(e).transform }));
  assert.ok(parseFloat(t.ry) > 2, "rotation vers la souris : " + t.ry);
  assert.match(t.m, /^matrix3d/, "transformation en 3D");
  await page.close();
});

test("le navigateur bloque un envoi sans nom ni e-mail", async () => {
  const page = await navigateur.newPage();
  await page.goto(SITE + "#contact");
  await page.click("button[type=submit]");
  assert.equal(await page.$eval("#nom", (e) => e.validity.valid), false);
  assert.equal(recus.length, 0);
  await page.close();
});

test("vitrine GitHub Pages : collection complète sans PHP, formulaire vers la messagerie, liens du bas conservés", async () => {
  const ctxV = await navigateur.newContext();
  const page = await ctxV.newPage();
  const demandes = [];
  // Simule https://compte.github.io/SITE-LIMART/ : seuls index.html et img/*.jpg|png existent (comme publier-vitrine).
  await page.route("https://limart-essai.github.io/**", (route) => {
    const chemin = new URL(route.request().url()).pathname.replace(/^\/SITE-LIMART\//, "") || "index.html";
    demandes.push(chemin);
    if (chemin === "index.html" || /^img\/[a-z-]+\.(jpg|png)$/.test(chemin)) {
      return route.fulfill({ body: readFileSync(join(RACINE_SITE, chemin)), contentType: chemin.endsWith(".html") ? "text/html; charset=utf-8" : chemin.endsWith(".png") ? "image/png" : "image/jpeg" });
    }
    return route.fulfill({ status: 404, body: "introuvable" });
  });
  const erreurs = [];
  page.on("pageerror", (e) => erreurs.push(e.message));
  await page.goto("https://limart-essai.github.io/SITE-LIMART/");
  await page.waitForSelector("article.work");
  assert.equal(await page.locator("article.work").count(), 8);
  assert.equal(await page.locator("#souverain .vente").textContent(), "Vendu");
  assert.equal(await page.getAttribute("footer .admin-link >> text=Espace artiste", "href"), "admin/", "le lien Espace artiste reste en bas");
  assert.equal(await page.getAttribute("footer .admin-link >> text=Vérifier une œuvre", "href"), "verifier.html");
  assert.ok(!demandes.some((d) => d.endsWith(".php")), "aucun appel PHP : " + demandes.join(", "));
  const statuts = await page.$$eval("article.work img", (l) => Promise.all(l.map((i) => fetch(i.src).then((r) => r.status))));
  assert.deepEqual(statuts, Array(8).fill(200), "chaque photo est publiée");
  await page.fill("#nom", "Claire Martin");
  await page.fill("#email", "claire@example.com");
  await page.selectOption("#oeuvre", "Libertas");
  await page.fill("#msg", "Bonjour");
  const mailto = page.waitForEvent("request", { predicate: (r) => r.url().startsWith("mailto:") }).catch(() => null);
  await page.click("#f button[type=submit]");
  assert.match(await page.textContent("#note"), /Votre messagerie s'ouvre avec la demande déjà rédigée/);
  const href = await page.evaluate(() => location.href);
  const vu = (await Promise.race([mailto, new Promise((r) => setTimeout(r, 1000))]))?.url() || href;
  if (vu.startsWith("mailto:")) {
    assert.match(decodeURIComponent(vu), /contactlimart@gmail\.com\?subject=Demande LIMART : Libertas&body=Nom : Claire Martin/);
  }
  assert.deepEqual(erreurs, []);
  await ctxV.close();
});

test("en-tête fin sans barre noire, menu du téléphone ; téléphone et e-mail au contact et en bas ; « Espace artiste »", async () => {
  const page = await navigateur.newPage({ viewport: { width: 390, height: 800 } });
  await page.goto(SITE);
  await page.waitForSelector("article.work");
  assert.equal(await page.locator(".contact-haut").count(), 0, "la barre noire du haut est retirée");
  assert.ok((await page.locator("header").boundingBox()).height <= 64, "en-tête fin");
  // Tout en haut, la petite barre « À l'affiche » ; première page : les tableaux qui défilent, puis la collection, l'artiste, et le contact avec les commandes.
  assert.ok((await page.locator("#accueil").boundingBox()).y < 120, "la salle 3D est la première page");
  assert.equal(await page.locator("header #pub").count(), 1, "une seule barre : logo, affiche et menu");
  assert.match(await page.textContent("h1"), /^Lima Bambas*Artiste peintre/, "titre principal pour Google");
  assert.deepEqual(await page.$$eval("body > section", (l) => l.map((e) => e.id)), ["accueil", "collection", "artiste", "contact"]);
  assert.equal(await page.locator("#contact footer").count(), 1, "le bas de page fait partie de la dernière page");
  assert.deepEqual(await page.$$eval("#menu .menu-liens a", (l) => l.map((a) => a.getAttribute("href"))), ["#accueil", "#collection", "#artiste", "#contact"]);
  assert.equal(await page.locator("#contact #commandes a[data-oeuvre='Commande']").count(), 1, "les commandes sont dans la page contact");
  // Menu du téléphone
  assert.equal(await page.locator("#menu").isVisible(), false);
  await page.click("#menu-btn");
  assert.equal(await page.getAttribute("#menu-btn", "aria-expanded"), "true");
  await page.waitForFunction(() => getComputedStyle(document.getElementById("menu")).visibility === "visible");
  await page.click('#menu .menu-liens a[href="#contact"]');
  assert.equal(await page.getAttribute("#menu-btn", "aria-expanded"), "false", "le menu se referme après un choix");
  for (const z of ["#contact", "footer"]) {
    assert.equal(await page.locator(`${z} a[href="tel:+33617860212"], ${z} :text("06 17 86 02 12")`).count() > 0, true, z + " : téléphone");
    assert.equal(await page.locator(`${z} :text("contactlimart@gmail.com")`).count() > 0, true, z + " : e-mail");
  }
  assert.equal((await page.textContent("footer .admin-link[href='admin/']")).trim(), "Espace artiste");
  assert.equal((await page.textContent("footer .admin-link[href='verifier.php']")).trim(), "Vérifier une œuvre");
  await page.close();
});

test("bouton rouge « Laisser un message » : visible partout, mène au formulaire, le message est enregistré", async () => {
  const page = await navigateur.newPage();
  await page.goto(SITE);
  await page.waitForSelector("article.work");
  const b = page.locator("#bouton-message");
  assert.ok(await b.isVisible());
  assert.equal((await b.textContent()).trim(), "Laisser un message");
  assert.equal(await b.evaluate((e) => getComputedStyle(e).backgroundColor), "rgb(193, 18, 31)", "rouge");
  await page.evaluate(() => document.getElementById("collection").scrollIntoView());
  await page.waitForTimeout(300);
  assert.ok(await b.isVisible(), "reste visible en descendant");
  await b.click();
  assert.equal(await page.inputValue("#oeuvre"), "Simple message");
  await page.waitForFunction(() => document.getElementById("bouton-message").classList.contains("cache"), null, { timeout: 10000 }); // se retire quand le formulaire est à l'écran
  assert.ok(await page.locator("#contact").isVisible());
  await page.fill("#nom", "Sophie");
  await page.fill("#email", "sophie@example.com");
  await page.fill("#tel", "06 22 33 44 55");
  await page.fill("#msg", "Bonjour, j'adore votre travail !");
  await page.click("button[type=submit]");
  await page.waitForFunction(() => document.querySelector("#note").textContent.length > 0, null, { timeout: 20000 });
  assert.match(await page.textContent("#note"), /bien été envoyée/);
  const [l] = lignes();
  assert.deepEqual(l.slice(1, 5), ["Sophie", "sophie@example.com", "06 22 33 44 55", "Simple message"]);
  await page.close();
});

test("parcours complet : un visiteur envoie une demande depuis le site", async () => {
  const page = await navigateur.newPage();
  const erreurs = [];
  page.on("pageerror", (e) => erreurs.push(e.message));
  await page.goto(SITE);
  await page.locator('a[data-oeuvre="Libertas"]').click();
  await page.fill("#nom", "Jean Dupont");
  await page.fill("#email", "jean.dupont@example.com");
  await page.fill("#tel", "+33 6 12 34 56 78");
  await page.fill("#msg", "Bonjour,\nLibertas est-elle toujours disponible ?");
  await page.click("button[type=submit]");
  await page.waitForFunction(() => document.querySelector("#note").textContent.length > 0, null, { timeout: 20000 });
  assert.match(await page.textContent("#note"), /bien été envoyée/);
  assert.equal(await page.inputValue("#nom"), "", "formulaire vidé");
  assert.deepEqual(erreurs, []);

  assert.equal(recus.length, 1);
  assert.equal(recus[0].m.subject, "Nouvelle demande LIMART : Libertas (Jean Dupont)");
  assert.equal(recus[0].m.replyTo.value[0].address, "jean.dupont@example.com");
  const [l] = lignes();
  assert.deepEqual(l.slice(1, 6), ["Jean Dupont", "jean.dupont@example.com", "+33 6 12 34 56 78", "Libertas", "envoyee"]);
  await page.close();
});

test("site sans serveur (problème réseau) : message de secours avec l'e-mail et le téléphone", async () => {
  const page = await navigateur.newPage();
  await page.route("**/contact.php", (r) => r.abort());
  await page.goto(SITE);
  await page.fill("#nom", "Test");
  await page.fill("#email", "test@example.com");
  await page.click("button[type=submit]");
  await page.waitForFunction(() => document.querySelector("#note").textContent.length > 0);
  assert.match(await page.textContent("#note"), /contactlimart@gmail\.com.*06 17 86 02 12/);
  assert.equal(await page.inputValue("#nom"), "Test", "la saisie n'est pas perdue");
  await page.close();
});

test("langues : le site s'ouvre en anglais ; le menu propose le français et l'espagnol, et le choix est gardé", async () => {
  const p = await navigateur.newPage();
  const erreurs = [];
  p.on("pageerror", (e) => erreurs.push(e.message));
  await p.goto(SITE + "?visite=100");
  await p.evaluate(() => localStorage.removeItem("limart-langue"));
  await p.reload();
  await p.waitForSelector("article.work");
  const lire = () => p.evaluate(() => ({
    lang: document.documentElement.lang,
    titre: document.querySelector("#salle-titre").textContent,
    compte: document.querySelector("#col-compte").textContent,
    bouton: document.querySelector(".work[data-etat=dispo] .actions .btn").textContent,
    option: [document.querySelector("#oeuvre option").textContent, document.querySelector("#oeuvre option").value],
    langue: document.querySelector("#f input[name=langue]").value,
  }));
  // Par défaut : anglais
  let r = await lire();
  assert.equal(r.lang, "en");
  assert.equal(r.titre, "The exhibition room");
  assert.equal(r.compte, "Eight original works. Eight unique pieces.");
  assert.equal(r.bouton, "Acquire this work");
  assert.deepEqual(r.option, ["Choose a work", "Choisir une œuvre"], "la galerie reçoit toujours la valeur en français");
  assert.match(await p.title(), /contemporary painter/);
  // Le choix de la langue est dans le menu
  await p.click("#menu-btn");
  await p.waitForSelector(".menu.ouvert [data-langue=es]");
  assert.deepEqual(await p.$$eval(".menu-langues button", (l) => l.map((b) => b.textContent)), ["English", "Français", "Español"]);
  await p.click("[data-langue=es]");
  r = await lire();
  assert.equal(r.lang, "es");
  assert.equal(r.titre, "La sala de exposición");
  assert.equal(r.compte, "Ocho obras originales. Ocho piezas únicas.");
  assert.equal(r.bouton, "Adquirir esta obra");
  assert.equal(r.langue, "es", "la langue part avec le formulaire");
  assert.equal(await p.getAttribute("[data-langue=es]", "aria-pressed"), "true");
  assert.match(await p.textContent("#artiste-texte"), /Pinto para traducir una transformación interior/);
  // Gardée au rechargement, puis le français
  await p.reload();
  await p.waitForSelector("article.work");
  assert.equal((await lire()).lang, "es");
  await p.evaluate(() => document.querySelector("[data-langue=fr]").click());
  r = await lire();
  assert.equal(r.titre, "La salle d'exposition");
  assert.equal(r.bouton, "Acquérir cette œuvre");
  assert.deepEqual(erreurs, []);
  await p.close();
  // Les réponses du formulaire et la page de vérification suivent la langue
  const f = new FormData(); f.set("langue", "en"); f.set("nom", ""); f.set("email", "");
  assert.equal((await (await fetch(URL_CONTACT, { method: "POST", body: f })).json()).message, "Please enter your name and email address.");
  assert.match(await (await fetch(SITE + "verifier.php")).text(), /<h1>Authenticity verification<\/h1>/, "en anglais par défaut");
  assert.match(await (await fetch(SITE + "verifier.php?lang=es")).text(), /<h1>Verificación de autenticidad<\/h1>/);
});
