// Boîte mail de test : reçoit les e-mails envoyés par la Cloud Function en local
// (port SMTP 2525) et les affiche sur http://127.0.0.1:5050, tels qu'ils arriveront dans Gmail.
import { SMTPServer } from "smtp-server";
import { simpleParser } from "mailparser";
import http from "node:http";

const mails = [];

new SMTPServer({
  authOptional: true,
  disabledCommands: ["STARTTLS"],
  onAuth: (auth, s, cb) => cb(null, { user: auth.username }),
  async onData(stream, session, cb) {
    try {
      const m = await simpleParser(stream);
      mails.unshift({ m, a: session.envelope.rcptTo.map((r) => r.address).join(", "), recu: new Date() });
      console.log(`E-mail reçu : ${m.subject}`);
      cb();
    } catch (e) { cb(e); }
  },
}).listen(2525, "127.0.0.1", () => console.log("SMTP de test prêt sur le port 2525"));

const esc = (s) => String(s ?? "").replace(/[&<>"]/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" })[c]);

http.createServer((req, res) => {
  const i = Number(new URL(req.url, "http://x").searchParams.get("i"));
  if (req.url.startsWith("/corps") && mails[i]) {
    res.writeHead(200, { "Content-Type": "text/html; charset=utf-8" });
    return res.end(mails[i].m.html || `<pre>${esc(mails[i].m.text)}</pre>`);
  }
  res.writeHead(200, { "Content-Type": "text/html; charset=utf-8" });
  res.end(`<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8"><meta http-equiv="refresh" content="5">
<title>Boîte mail de test LIMART</title>
<style>body{font:15px/1.5 Arial,sans-serif;margin:0;background:#f2f2f2}header{background:#0a0a0a;color:#fff;padding:16px 24px}
.m{background:#fff;margin:20px auto;max-width:760px;border:1px solid #ddd}.h{padding:14px 20px;border-bottom:1px solid #eee;font-size:14px}
.h b{display:inline-block;width:90px;color:#777;font-weight:normal}iframe{width:100%;height:640px;border:0}p.v{text-align:center;color:#777;margin:60px}</style></head><body>
<header><b>Boîte mail de test LIMART</b> : e-mails reçus en local (actualisation automatique). Rien n'est envoyé à Gmail ici.</header>
${mails.length ? mails.map((x, i) => `<div class="m"><div class="h">
<div><b>À</b>${esc(x.a)}</div><div><b>De</b>${esc(x.m.from?.text)}</div><div><b>Répondre à</b>${esc(x.m.replyTo?.text)}</div>
<div><b>Objet</b><strong>${esc(x.m.subject)}</strong></div><div><b>Reçu</b>${x.recu.toLocaleString("fr-FR")}</div></div>
<iframe src="/corps?i=${i}" sandbox="allow-popups allow-popups-to-escape-sandbox"></iframe></div>`).join("") : '<p class="v">Aucun e-mail pour l\'instant. Envoyez une demande ou demandez une connexion admin.</p>'}
</body></html>`);
}).listen(5050, "127.0.0.1", () => console.log("Boîte mail de test : http://127.0.0.1:5050"));
