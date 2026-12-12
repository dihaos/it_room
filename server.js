import express from "express";
import { createHash } from "node:crypto";
import { fileURLToPath, pathToFileURL } from "node:url";
import { formats, groups, normalizeApplication, validateApplication } from "./public/application-fields.js";

const publicDirectory = fileURLToPath(new URL("./public/", import.meta.url));
const sendError = "Не удалось отправить заявку. Попробуйте ещё раз.";
const rateMessage = "Слишком много заявок. Попробуйте чуть позже.";
const pendingMessage = "Эта заявка уже отправляется. Попробуйте чуть позже.";
const minute = 60_000;

function applicationKey({ name, contact, group, format }) {
  const normalizedName = name.toLowerCase().replace(/\p{Zs}+/gu, " ");
  const telegram = contact.match(/^(?:@|(?:https?:\/\/)?t\.me\/)([a-z\d_]+)\/?$/i);
  const normalizedContact = telegram ? `telegram:${telegram[1].toLowerCase()}` : `phone:${contact.replace(/\D/g, "")}`;
  const key = JSON.stringify([normalizedName, normalizedContact, group, format]);
  return createHash("sha256").update(key).digest("hex");
}

export function createApp({
  botToken = process.env.TELEGRAM_BOT_TOKEN,
  chatId = process.env.TELEGRAM_CHAT_ID,
  telegramApiUrl = "https://api.telegram.org",
} = {}) {
  const app = express();
  app.disable("x-powered-by");
  const attempts = [];
  const recent = new Map();

  app.use((_req, res, next) => {
    res.set({
      "Content-Security-Policy": "default-src 'self'; img-src 'self' https:; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
      "X-Content-Type-Options": "nosniff",
      "X-Frame-Options": "DENY",
      "Referrer-Policy": "strict-origin-when-cross-origin",
    });
    next();
  });

  app.post("/api/applications", (_req, res, next) => {
    res.set("Cache-Control", "no-store");
    next();
  }, express.json({ limit: "4kb", inflate: false }), async (req, res) => {
    const application = normalizeApplication(req.body);
    const errors = validateApplication(application);

    if (Object.keys(errors).length) {
      return res.status(400).json({ message: "Проверьте поля формы.", errors });
    }

    if (!botToken?.trim() || !chatId?.trim()) {
      return res.status(503).json({ message: sendError });
    }

    const now = Date.now();
    while (attempts[0]?.time <= now - 5 * minute) attempts.shift();
    for (const [key, entry] of recent) {
      if (entry.expires <= now) recent.delete(key);
    }

    const key = applicationKey(application);
    const previous = recent.get(key);
    if (previous?.delivered) return res.status(201).json({ ok: true });

    const client = req.ip;
    const fromClient = attempts.filter((attempt) => attempt.client === client);
    const fromEveryone = attempts.filter((attempt) => attempt.time > now - minute);
    const retryAt = Math.max(
      previous?.expires ?? 0,
      fromClient.length >= 5 ? fromClient[0].time + 5 * minute : 0,
      fromEveryone.length >= 20 ? fromEveryone[0].time + minute : 0,
    );
    if (retryAt > now) {
      res.set("Retry-After", String(Math.ceil((retryAt - now) / 1000)));
      return res.status(429).json({ message: previous ? pendingMessage : rateMessage });
    }

    attempts.push({ time: now, client });
    const entry = { expires: now + 15_000, delivered: false };
    recent.set(key, entry);

    const { name, contact, group, format } = application;
    const forChild = group === "children";
    const text = [
      "Новая заявка на курс IT Room",
      `${forChild ? "Имя родителя" : "Имя"}: ${name}`,
      `${forChild ? "Контакт родителя" : "Контакт"}: ${contact}`,
      `Группа: ${groups[group]}`,
      `Формат: ${formats[format]}`,
    ].join("\n");

    try {
      const response = await fetch(`${telegramApiUrl}/bot${botToken.trim()}/sendMessage`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ chat_id: chatId.trim(), text, link_preview_options: { is_disabled: true } }),
        redirect: "error",
        signal: AbortSignal.timeout(8_000),
      });
      const result = await response.json();
      if (response.ok && result?.ok === true) {
        entry.delivered = true;
        entry.expires = Date.now() + 5 * minute;
      }
    } catch {
      entry.delivered = false;
    } finally {
      if (!entry.delivered && recent.get(key) === entry) recent.delete(key);
    }

    return entry.delivered ? res.status(201).json({ ok: true }) : res.status(502).json({ message: sendError });
  });

  app.use((error, req, res, next) => {
    if (error.type === "entity.parse.failed") {
      return res.status(400).json({ message: "Отправьте данные формы в формате JSON." });
    }
    if (error.type === "entity.too.large") {
      return res.status(413).json({ message: "Данные заявки слишком длинные." });
    }
    if (error.type === "encoding.unsupported" || error.type === "charset.unsupported") {
      return res.status(415).json({ message: "Отправьте данные формы в формате JSON UTF-8 без сжатия." });
    }
    return next(error);
  });

  app.use(express.static(publicDirectory));
  return app;
}

if (process.argv[1] && pathToFileURL(process.argv[1]).href === import.meta.url) {
  const port = Number(process.env.PORT || 3000);
  const server = createApp().listen(port, "127.0.0.1", () => {
    console.log(`IT Room — http://127.0.0.1:${server.address().port}`);
  });
}
