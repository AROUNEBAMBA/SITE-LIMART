// npm run activer-2fa : installe la double authentification par application (Google Authenticator…).
// Crée une clé secrète et 8 codes de secours, les enregistre dans config.php (Hostinger) et
// outils/config.local.php (ordinateur), puis ouvre une page avec le QR code à scanner.
// Déjà installée ? « npm run activer-2fa -- --nouveau » remplace la clé (le téléphone devra rescanner).
import { readFileSync, writeFileSync } from "node:fs";
import { randomBytes, randomInt, createHash } from "node:crypto";
import { join, dirname } from "node:path";
import { fileURLToPath } from "node:url";
import { exec } from "node:child_process";
import QRCode from "qrcode";

const RACINE = join(dirname(fileURLToPath(import.meta.url)), "..");
const FICHIERS = [join(RACINE, "config.php"), join(RACINE, "outils", "config.local.php")];
const PAGE = join(RACINE, "outils", "double-authentification-LIMART.html");
const DEBUT = "    // --- Double authentification (créée par npm run activer-2fa : ne pas modifier à la main) ---";
const FIN = "    // --- fin double authentification ---";
const BLOC = /\n[ \t]*\/\/ --- Double authentification[\s\S]*?\/\/ --- fin double authentification ---[^\n]*/;
const B32 = "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567";

function base32(octets) {
  let bits = "", s = "";
  for (const o of octets) bits += o.toString(2).padStart(8, "0");
  for (let i = 0; i + 5 <= bits.length; i += 5) s += B32[parseInt(bits.slice(i, i + 5), 2)];
  return s;
}

const contenus = FICHIERS.map((f) => readFileSync(f, "utf8"));
const dejaLa = contenus.some((c) => BLOC.test(c));
if (dejaLa && !process.argv.includes("--nouveau")) {
  console.log("La double authentification est déjà installée.\n"
    + "Pour créer une nouvelle clé (nouveau téléphone, ou codes de secours perdus) :\n"
    + "  npm run activer-2fa -- --nouveau\n"
    + "L'ancienne clé et les anciens codes de secours cesseront alors de fonctionner.");
  process.exit(0);
}

const secret = base32(randomBytes(20)); // 160 bits, recommandation RFC 4226
const codes = Array.from({ length: 8 }, () => {
  const c = Array.from({ length: 12 }, () => B32[randomInt(32)]).join("");
  return `${c.slice(0, 4)}-${c.slice(4, 8)}-${c.slice(8)}`;
});
const empreintes = codes.map((c) => createHash("sha256").update(c.replace(/-/g, "")).digest("hex"));

const bloc = [
  DEBUT,
  "    // Clé secrète partagée avec l'application du téléphone.",
  `    'admin_totp_secret' => '${secret}',`,
  "    // Empreintes des codes de secours (les codes eux-mêmes ne sont pas enregistrés ici).",
  "    'admin_codes_secours' => [",
  ...empreintes.map((e) => `        '${e}',`),
  "    ],",
  FIN,
].join("\n");

FICHIERS.forEach((f, i) => {
  let c = contenus[i].replace(BLOC, "");
  const fin = c.lastIndexOf("\n];");
  if (fin < 0) throw new Error(`Fin du tableau introuvable dans ${f}`);
  c = c.slice(0, fin) + "\n" + bloc + c.slice(fin);
  writeFileSync(f, c);
});

const uri = `otpauth://totp/LIMART:${encodeURIComponent("Gestion des oeuvres")}?secret=${secret}&issuer=LIMART&algorithm=SHA1&digits=6&period=30`;
const qr = await QRCode.toString(uri, { type: "svg", margin: 2, errorCorrectionLevel: "M" });
const cleLisible = secret.match(/.{1,4}/g).join(" ");
const date = new Date().toLocaleString("fr-FR");

writeFileSync(PAGE, `<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>LIMART : installer la double authentification</title>
<style>
body{margin:0;background:#f6f6f6;color:#0a0a0a;font:16px/1.6 Arial,sans-serif}
.p{max-width:760px;margin:0 auto;padding:32px 20px 60px}
h1{font:400 34px Georgia,serif;margin:0 0 6px}h2{font:400 24px Georgia,serif;margin:0 0 10px}
.c{background:#fff;border:1px solid #e3e3e3;padding:26px 28px;margin-top:20px}
.qr{width:260px;height:260px;margin:10px auto;display:block}.qr svg{width:100%;height:100%}
.cle{font:20px/1.4 Consolas,monospace;letter-spacing:.08em;background:#fafafa;border:1px solid #e3e3e3;padding:10px 14px;text-align:center;word-break:break-all}
.codes{display:grid;grid-template-columns:1fr 1fr;gap:10px 24px;font:22px Consolas,monospace;letter-spacing:.06em;margin:14px 0}
.codes div{border:1px dashed #bbb;padding:8px 12px;text-align:center}
.alerte{border-left:4px solid #a4161a;background:#fbeeee;padding:12px 16px;margin-top:14px}
.ok{border-left:4px solid #2e7d32;background:#eef7ef;padding:12px 16px;margin-top:14px}
button{font:15px Arial;padding:10px 20px;background:#0a0a0a;color:#fff;border:0;cursor:pointer}
ol{padding-left:22px}li{margin:6px 0}small{color:#6b6b6b}
@media print{.non-imprime{display:none}body{background:#fff}.c{border:0;padding:0;break-inside:avoid}}
</style></head><body><div class="p">
<h1>LIMART · Double authentification</h1>
<small>Créée le ${date}</small>

<div class="c non-imprime">
<h2>1. Installer l'application sur votre téléphone</h2>
<p>Installez <strong>Google Authenticator</strong> (gratuite), depuis le <strong>Play Store</strong> (Android) ou l'<strong>App Store</strong> (iPhone).
Microsoft Authenticator ou une autre application d'authentification fonctionne aussi.</p>
</div>

<div class="c">
<h2>2. Scanner ce QR code</h2>
<ol><li>Ouvrez l'application, touchez <strong>+</strong> puis <strong>Scanner un code QR</strong>.</li>
<li>Visez le carré ci-dessous avec l'appareil photo.</li>
<li>Une ligne <strong>LIMART</strong> apparaît avec un code à 6 chiffres qui change toutes les 30 secondes.</li></ol>
<div class="qr">${qr}</div>
<p><small>Impossible de scanner ? Choisissez « Saisir une clé de configuration », nom : LIMART, clé :</small></p>
<div class="cle">${cleLisible}</div>
</div>

<div class="c non-imprime">
<h2>3. Se connecter</h2>
<p>Sur la page de gestion : votre adresse e-mail, votre mot de passe, puis le code à 6 chiffres affiché par l'application.</p>
<div class="ok">Le même téléphone fonctionne sur l'ordinateur <strong>et</strong> sur le site en ligne (Hostinger) : la clé est déjà dans <code>config.php</code>.</div>
</div>

<div class="c">
<h2>Codes de secours LIMART</h2>
<p>Si vous perdez votre téléphone, chacun de ces codes permet <strong>une seule</strong> connexion (à la place du code à 6 chiffres).
<strong>Imprimez-les ou recopiez-les</strong> et rangez-les en lieu sûr, loin de l'ordinateur.</p>
<div class="codes">${codes.map((c) => `<div>${c}</div>`).join("")}</div>
<p class="non-imprime"><button onclick="print()">Imprimer le QR code et les codes de secours</button></p>
<div class="alerte non-imprime">Ne montrez cette page à personne : elle permet d'entrer dans votre espace de gestion. Après avoir scanné le QR code et imprimé les codes, fermez-la et supprimez le fichier <code>outils/double-authentification-LIMART.html</code>.</div>
</div>
</div></body></html>`);

console.log(`Double authentification installée dans config.php et outils/config.local.php.\nPage à ouvrir : ${PAGE}`);
if (!process.argv.includes("--sans-ouvrir")) exec(`start "" "${PAGE}"`);
