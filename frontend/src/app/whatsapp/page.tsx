"use client";

import { FormEvent, useCallback, useEffect, useRef, useState } from "react";
import { Bot, Check, Copy, FileText, MessageCircle, Plus, RotateCcw, Send, Trash2 } from "lucide-react";
import { api } from "@/lib/api";
import { useToast } from "@/components/Toaster";
import { useConfirm } from "@/components/ConfirmDialog";
import Card from "@/components/Card";
import ImageUpload from "@/components/ImageUpload";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Switch } from "@/components/ui/switch";
import { Textarea } from "@/components/ui/textarea";

type Texts = { welcome_text: string | null; fallback_text: string | null; away_text: string | null; handoff_text: string | null };
type BotConfig = Texts & {
  enabled: boolean;
  timezone: string;
  business_hours: Record<string, [string, string]> | null;
  handoff_keywords: string[] | null;
  handoff_minutes: number;
  defaults: Texts & { handoff_keywords: string[] };
};
type Rule = { id: number; name: string; enabled: boolean; keywords: string[] | null; reply_text: string; buttons: string[] | null; media_url: string | null };
type Template = { key: string; label: string; rules: string[] };
type Data = {
  connection: { connected: boolean; phone?: string; name?: string; phone_number_id?: string; waba_id?: string };
  webhook: { url: string; verify_token: string };
  bot: BotConfig;
  rules: Rule[];
  templates: Template[];
  usage: { month_sent: number; free_limit: number };
};
type Media = { link: string; caption?: string; filename?: string };
type Reply =
  | { type: "text"; text: { body: string } }
  | { type: "image"; image: Media }
  | { type: "document"; document: Media }
  | {
      type: "interactive";
      interactive: {
        type: "button" | "list";
        header?: { type: "image" | "document"; image?: Media; document?: Media };
        body: { text: string };
        action: { buttons?: { reply: { id: string; title: string } }[]; sections?: { rows: { id: string; title: string }[] }[] };
      };
    };
type ChatLine = { from: "user" | "bot"; reply?: Reply; text?: string };
type Contact = {
  id: number;
  name: string | null;
  phone: string | null;
  last_inbound_at: string | null;
  paused: boolean;
  handoff_at: string | null;
  last_message?: { author: string; body: string; created_at: string } | null;
};
type Msg = { id: number; author: "customer" | "bot" | "human"; body: string; created_at: string };

const DAYS = ["Domingo", "Lunes", "Martes", "Miércoles", "Jueves", "Viernes", "Sábado"];
const list = (s: string) => s.split(",").map((x) => x.trim()).filter(Boolean);

export default function WhatsappBotPage() {
  const [data, setData] = useState<Data | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = () =>
    api<Data>("/whatsapp/bot")
      .then((d) => {
        setData(d);
        setError(null);
      })
      .catch((e) => setError(e instanceof Error ? e.message : "No se pudo cargar"));

  useEffect(() => {
    void load();
  }, []);

  if (error) return <p className="text-sm text-error">{error}</p>;
  if (!data) return <div className="h-40 animate-pulse rounded-2xl bg-muted" />;

  return (
    <div className="teko-enter grid gap-6 xl:grid-cols-[minmax(0,1fr)_380px]">
      <h1 className="sr-only">Bot de WhatsApp</h1>
      <div className="min-w-0 space-y-6">
        <ConnectionCard data={data} onChange={setData} onDisconnect={load} />
        {data.connection.connected && <ConversationsCard />}
        <BotCard bot={data.bot} onSaved={(bot) => setData({ ...data, bot })} />
        <RulesCard rules={data.rules} templates={data.templates} onChange={(rules) => setData({ ...data, rules })} />
      </div>
      <aside className="min-w-0">
        <div className="xl:sticky xl:top-0">
          <Simulator />
        </div>
      </aside>
    </div>
  );
}

// ── Conexión ─────────────────────────────────────────────────────────────

function ConnectionCard({ data, onChange, onDisconnect }: { data: Data; onChange: (d: Data) => void; onDisconnect: () => void }) {
  const toast = useToast();
  const confirm = useConfirm();
  const [form, setForm] = useState({ phone_number_id: "", waba_id: "", access_token: "" });
  const [busy, setBusy] = useState(false);
  const c = data.connection;

  async function connect(e: FormEvent) {
    e.preventDefault();
    setBusy(true);
    try {
      onChange(await api<Data>("/whatsapp/connection", { method: "PUT", body: form }));
      setForm({ phone_number_id: "", waba_id: "", access_token: "" });
      toast("success", "WhatsApp conectado", "Ahora configura el webhook en Meta para que el bot reciba los mensajes.");
    } catch (err) {
      toast("error", "No se pudo conectar", err instanceof Error ? err.message : undefined);
    } finally {
      setBusy(false);
    }
  }

  async function disconnect() {
    const ok = await confirm({
      title: "¿Desconectar WhatsApp?",
      description: "El bot dejará de responder. Tus reglas y textos se conservan.",
      confirmLabel: "Desconectar",
      destructive: true,
    });
    if (!ok) return;
    try {
      await api("/whatsapp/connection", { method: "DELETE" });
      onDisconnect();
    } catch (err) {
      toast("error", "No se pudo desconectar", err instanceof Error ? err.message : undefined);
    }
  }

  return (
    <Card title="Conexión">
      {c.connected ? (
        <div className="space-y-4">
          <div className="flex flex-wrap items-center gap-3 rounded-xl bg-background p-3">
            <MessageCircle className="size-5 text-[#25D366]" />
            <div className="min-w-0 flex-1">
              <p className="text-sm font-medium">{c.name}</p>
              <p className="text-xs text-muted-foreground">{c.phone}</p>
            </div>
            <Button variant="ghost" size="sm" onClick={disconnect}>Desconectar</Button>
          </div>
          <UsageBar usage={data.usage} />
          <WebhookInfo webhook={data.webhook} />
        </div>
      ) : (
        <form onSubmit={connect} className="space-y-4">
          <p className="text-sm text-muted-foreground">
            En Meta: <b>Business Settings → Usuarios del sistema</b>, crea un usuario, asígnale tu app y tu cuenta de WhatsApp, y genera un
            token con los permisos <code>whatsapp_business_messaging</code> y <code>whatsapp_business_management</code>. El ID del número y el
            de la cuenta (WABA) están en tu app → WhatsApp → Configuración de la API.
          </p>
          <div className="grid gap-3 sm:grid-cols-2">
            <div className="space-y-1.5">
              <Label htmlFor="wa-phone">ID del número de teléfono</Label>
              <Input id="wa-phone" inputMode="numeric" required value={form.phone_number_id} onChange={(e) => setForm({ ...form, phone_number_id: e.target.value.trim() })} />
            </div>
            <div className="space-y-1.5">
              <Label htmlFor="wa-waba">ID de la cuenta de WhatsApp (WABA)</Label>
              <Input id="wa-waba" inputMode="numeric" required value={form.waba_id} onChange={(e) => setForm({ ...form, waba_id: e.target.value.trim() })} />
            </div>
          </div>
          <div className="space-y-1.5">
            <Label htmlFor="wa-token">Token del usuario del sistema</Label>
            <Input id="wa-token" type="password" autoComplete="off" required value={form.access_token} onChange={(e) => setForm({ ...form, access_token: e.target.value.trim() })} />
          </div>
          <Button type="submit" disabled={busy}>{busy ? "Verificando con Meta…" : "Conectar WhatsApp"}</Button>
        </form>
      )}
    </Card>
  );
}

/** Mensajes enviados este mes frente a los 1.000 gratis de Meta (a partir del 1.001 se cobran). */
function UsageBar({ usage }: { usage: Data["usage"] }) {
  const pct = Math.min(100, Math.round((usage.month_sent / usage.free_limit) * 100));
  const color = pct >= 100 ? "bg-error" : pct >= 80 ? "bg-[#e5c26b]" : "bg-[#25D366]";
  return (
    <div className="space-y-1.5 rounded-xl border border-border p-3">
      <div className="flex items-baseline justify-between gap-2 text-sm">
        <span className="font-medium">Mensajes enviados este mes</span>
        <span className="tabular-nums text-muted-foreground">
          {usage.month_sent.toLocaleString("es-DO")} / {usage.free_limit.toLocaleString("es-DO")} gratis
        </span>
      </div>
      <div className="h-1.5 overflow-hidden rounded-full bg-muted" role="progressbar" aria-valuenow={pct} aria-valuemin={0} aria-valuemax={100} aria-label="Uso de mensajes gratis">
        <div className={`h-full ${color}`} style={{ width: `${pct}%` }} />
      </div>
      <p className="text-[11px] text-muted-foreground">
        {pct >= 100
          ? "Superaste los mensajes gratis: Meta cobra cada respuesta adicional este mes."
          : pct >= 80
            ? "Te acercas al límite gratis. El bot ya ahorra mensajes (no responde a «gracias» ni repite el menú)."
            : "Meta regala 1.000 respuestas al mes por número. Los chats que llegan desde anuncios «clic a WhatsApp» son gratis durante 7 días."}{" "}
        Cuenta aproximada: Meta mide el mes en la zona horaria de tu cuenta.
      </p>
    </div>
  );
}

// ── Conversaciones ───────────────────────────────────────────────────────

const when = (iso: string) => new Date(iso).toLocaleString("es-DO", { dateStyle: "short", timeStyle: "short" });

function ConversationsCard() {
  const [list, setList] = useState<Contact[] | null>(null);
  // Las notificaciones enlazan aquí con ?chat=ID para abrir ese chat. Se monta tras cargar datos, así que window existe.
  const [open, setOpen] = useState<number | null>(() => Number(new URLSearchParams(window.location.search).get("chat")) || null);

  const loadList = useCallback(() => {
    api<Contact[]>("/whatsapp/conversations").then(setList).catch(() => setList([]));
  }, []);

  useEffect(() => {
    loadList();
    const t = setInterval(loadList, 30000);
    return () => clearInterval(t);
  }, [loadList]);

  return (
    <Card title="Conversaciones">
      {list === null ? (
        <div className="h-20 animate-pulse rounded-xl bg-muted" />
      ) : list.length === 0 ? (
        <p className="rounded-xl bg-background p-4 text-center text-sm text-muted-foreground">Aún no hay chats. Aquí verás lo que te escriben los clientes.</p>
      ) : (
        <ul className="max-h-72 space-y-1 overflow-y-auto">
          {list.map((c) => (
            <li key={c.id}>
              <button
                type="button"
                onClick={() => setOpen(open === c.id ? null : c.id)}
                aria-expanded={open === c.id}
                className={`flex w-full items-start gap-3 rounded-xl p-2.5 text-left hover:bg-muted ${open === c.id ? "bg-muted" : "bg-background"}`}
              >
                <span className="min-w-0 flex-1">
                  <span className="flex items-center gap-2">
                    <span className="truncate text-sm font-medium">{c.name || c.phone || "Cliente"}</span>
                    {c.handoff_at ? (
                      <span className="shrink-0 rounded-full bg-[#f0716a]/15 px-2 text-[11px] text-[#f0716a]">Pidió una persona</span>
                    ) : c.paused ? (
                      <span className="shrink-0 rounded-full bg-muted px-2 text-[11px] text-muted-foreground">Bot en pausa</span>
                    ) : null}
                  </span>
                  <span className="block truncate text-xs text-muted-foreground">
                    {c.last_message ? `${c.last_message.author === "customer" ? "" : c.last_message.author === "bot" ? "Bot: " : "Tú: "}${c.last_message.body}` : ""}
                  </span>
                </span>
                {c.last_inbound_at && <span className="shrink-0 text-[11px] text-muted-foreground">{when(c.last_inbound_at)}</span>}
              </button>
            </li>
          ))}
        </ul>
      )}
      {open !== null && <Thread key={open} id={open} onChanged={loadList} />}
    </Card>
  );
}

function Thread({ id, onChanged }: { id: number; onChanged: () => void }) {
  const toast = useToast();
  const [data, setData] = useState<{ contact: Contact; messages: Msg[] } | null>(null);
  const [canReply, setCanReply] = useState(true);
  const [text, setText] = useState("");
  const [busy, setBusy] = useState(false);
  const end = useRef<HTMLDivElement>(null);

  const show = useCallback((d: { contact: Contact; messages: Msg[] }) => {
    setData(d);
    // WhatsApp solo deja escribir texto libre dentro de las 24 h desde el último mensaje del cliente.
    setCanReply(!!d.contact.last_inbound_at && Date.now() - new Date(d.contact.last_inbound_at).getTime() < 24 * 3600 * 1000);
  }, []);

  useEffect(() => {
    const load = () => api<{ contact: Contact; messages: Msg[] }>(`/whatsapp/conversations/${id}`).then(show).catch(() => {});
    void load();
    const t = setInterval(load, 15000);
    return () => clearInterval(t);
  }, [id, show]);

  // Con llaves: scrollIntoView ya devuelve una promesa en Chrome y React la tomaría como función de limpieza.
  useEffect(() => {
    end.current?.scrollIntoView({ block: "end" });
  }, [data?.messages.length]);

  async function send(e: FormEvent) {
    e.preventDefault();
    if (!text.trim()) return;
    setBusy(true);
    try {
      show(await api<{ contact: Contact; messages: Msg[] }>(`/whatsapp/conversations/${id}/reply`, { method: "POST", body: { text } }));
      setText("");
      onChanged();
    } catch (err) {
      toast("error", "No se pudo enviar", err instanceof Error ? err.message : undefined);
    } finally {
      setBusy(false);
    }
  }

  async function resume() {
    try {
      const contact = await api<Contact>(`/whatsapp/conversations/${id}/resume`, { method: "POST" });
      setData((d) => (d ? { ...d, contact } : d));
      onChanged();
      toast("success", "El bot vuelve a responder este chat");
    } catch (err) {
      toast("error", "No se pudo reactivar el bot", err instanceof Error ? err.message : undefined);
    }
  }

  if (!data) return <div className="mt-3 h-40 animate-pulse rounded-xl bg-muted" />;
  const c = data.contact;

  return (
    <div className="mt-3 space-y-2 rounded-xl border border-border p-3">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-sm font-medium">
          {c.name || "Cliente"} {c.phone && <span className="font-normal text-muted-foreground">· {c.phone}</span>}
        </p>
        {(c.paused || c.handoff_at) && (
          <Button size="sm" variant="ghost" onClick={resume}>
            <Bot className="size-3.5" /> Devolver al bot
          </Button>
        )}
      </div>
      <div className="flex max-h-80 flex-col gap-1.5 overflow-y-auto rounded-xl bg-[#0b141a] p-3">
        {data.messages.map((m) => (
          <div
            key={m.id}
            className={`max-w-[85%] whitespace-pre-line rounded-xl px-3 py-1.5 text-[13px] leading-snug text-white ${m.author === "customer" ? "bg-[#202c33]" : "ml-auto bg-[#005c4b]"}`}
          >
            {m.author === "bot" && <span className="block text-[10px] text-white/50">Bot</span>}
            {m.body}
            <span className="block text-right text-[10px] text-white/40">{when(m.created_at)}</span>
          </div>
        ))}
        <div ref={end} />
      </div>
      {canReply ? (
        <form onSubmit={send} className="flex gap-2">
          <Textarea rows={2} maxLength={4096} value={text} onChange={(e) => setText(e.target.value)} placeholder="Responder como persona (el bot queda en pausa)" aria-label="Respuesta al cliente" />
          <Button type="submit" disabled={busy || !text.trim()} aria-label="Enviar respuesta">
            <Send className="size-4" />
          </Button>
        </form>
      ) : (
        <p className="text-xs text-muted-foreground">Pasaron más de 24 h desde su último mensaje: WhatsApp no permite escribirle hasta que el cliente vuelva a escribir.</p>
      )}
    </div>
  );
}

function WebhookInfo({ webhook }: { webhook: Data["webhook"] }) {
  return (
    <div className="space-y-2 rounded-xl border border-border p-3">
      <p className="text-sm font-medium">Último paso: el webhook</p>
      <p className="text-xs text-muted-foreground">
        En tu app de Meta → WhatsApp → Configuración, pega estos dos datos en «Webhook», pulsa «Verificar y guardar» y suscríbete al campo{" "}
        <code>messages</code>.
      </p>
      <CopyRow label="URL de devolución" value={webhook.url} />
      <CopyRow label="Token de verificación" value={webhook.verify_token} />
    </div>
  );
}

function CopyRow({ label, value }: { label: string; value: string }) {
  const [copied, setCopied] = useState(false);
  return (
    <div className="flex items-center gap-2 rounded-lg bg-background p-2 text-xs">
      <span className="w-36 shrink-0 text-muted-foreground">{label}</span>
      <code className="min-w-0 flex-1 truncate font-mono">{value}</code>
      <button
        type="button"
        aria-label={`Copiar ${label}`}
        className="shrink-0 rounded-full p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
        onClick={() => navigator.clipboard.writeText(value).then(() => { setCopied(true); setTimeout(() => setCopied(false), 1500); })}
      >
        {copied ? <Check className="size-3.5" /> : <Copy className="size-3.5" />}
      </button>
    </div>
  );
}

// ── Comportamiento ───────────────────────────────────────────────────────

function BotCard({ bot, onSaved }: { bot: BotConfig; onSaved: (b: BotConfig) => void }) {
  const toast = useToast();
  const [form, setForm] = useState(bot);
  const [keywords, setKeywords] = useState((bot.handoff_keywords ?? bot.defaults.handoff_keywords).join(", "));
  const [busy, setBusy] = useState(false);
  const hours = form.business_hours ?? {};

  async function save(patch?: Partial<BotConfig>) {
    setBusy(true);
    const next = { ...form, ...patch };
    try {
      const { bot: saved } = await api<{ bot: BotConfig }>("/whatsapp/bot", {
        method: "PUT",
        body: {
          enabled: next.enabled,
          timezone: next.timezone,
          business_hours: next.business_hours && Object.keys(next.business_hours).length ? next.business_hours : null,
          welcome_text: next.welcome_text || null,
          fallback_text: next.fallback_text || null,
          away_text: next.away_text || null,
          handoff_text: next.handoff_text || null,
          handoff_keywords: list(keywords).length ? list(keywords) : null,
          handoff_minutes: next.handoff_minutes,
        },
      });
      setForm(saved);
      onSaved(saved);
      toast("success", patch ? (saved.enabled ? "Bot activado" : "Bot pausado") : "Cambios guardados");
    } catch (e) {
      toast("error", "No se pudo guardar", e instanceof Error ? e.message : undefined);
    } finally {
      setBusy(false);
    }
  }

  const setDay = (d: number, range: [string, string] | null) => {
    const next = { ...hours };
    if (range) next[d] = range;
    else delete next[d];
    setForm({ ...form, business_hours: next });
  };

  const text = (key: keyof Texts, label: string, hint: string) => (
    <div className="space-y-1.5">
      <Label htmlFor={`wa-${key}`}>{label}</Label>
      <Textarea id={`wa-${key}`} rows={2} maxLength={1024} value={form[key] ?? ""} placeholder={bot.defaults[key] ?? ""} onChange={(e) => setForm({ ...form, [key]: e.target.value })} />
      <p className="text-[11px] text-muted-foreground">{hint}</p>
    </div>
  );

  return (
    <Card title="Comportamiento del bot">
      <div className="space-y-5">
        <label className="flex items-center justify-between gap-3 rounded-xl bg-background p-3">
          <span>
            <span className="block text-sm font-medium">{form.enabled ? "Bot activo" : "Bot pausado"}</span>
            <span className="block text-xs text-muted-foreground">Cuando está activo responde solo a cada mensaje que llegue.</span>
          </span>
          <Switch checked={form.enabled} disabled={busy} onCheckedChange={(v) => save({ enabled: v })} aria-label="Activar bot" />
        </label>

        <p className="rounded-xl bg-background p-3 text-xs text-muted-foreground">
          Escribe <code>{"{nombre}"}</code> en cualquier texto para usar el nombre del cliente («¡Hola, {"{nombre}"}!»). Para ahorrar mensajes, el bot no
          responde a «gracias», «ok» ni stickers, y tras 2 «no entendí» seguidos pasa el chat a una persona.
        </p>
        {text("welcome_text", "Bienvenida", "Al primer mensaje (o tras 24 h sin escribir). Se muestran tus reglas como menú.")}
        {text("fallback_text", "Cuando no entiende", "Si el mensaje no coincide con ninguna regla. También muestra el menú. A la tercera vez, pasa con una persona.")}

        <div className="space-y-2">
          <Label>Horario de atención humana</Label>
          <p className="text-[11px] text-muted-foreground">Fuera de este horario el bot avisa (una vez cada 12 h) y sigue ayudando. Sin días marcados = siempre abierto.</p>
          <div className="space-y-1.5">
            {DAYS.map((name, d) => {
              const r = hours[d];
              return (
                <div key={d} className="flex items-center gap-3 text-sm">
                  <label className="flex w-28 items-center gap-2">
                    <input type="checkbox" checked={!!r} onChange={(e) => setDay(d, e.target.checked ? ["09:00", "18:00"] : null)} />
                    {name}
                  </label>
                  {r ? (
                    <span className="flex items-center gap-2">
                      <input type="time" className="ui-control w-28 py-1" value={r[0]} onChange={(e) => setDay(d, [e.target.value, r[1]])} aria-label={`${name} abre`} />
                      <span className="text-muted-foreground">a</span>
                      <input type="time" className="ui-control w-28 py-1" value={r[1]} onChange={(e) => setDay(d, [r[0], e.target.value])} aria-label={`${name} cierra`} />
                    </span>
                  ) : (
                    <span className="text-xs text-muted-foreground">Cerrado</span>
                  )}
                </div>
              );
            })}
          </div>
        </div>
        {text("away_text", "Aviso fuera de horario", "Va dentro del mismo mensaje que la respuesta del bot (un solo mensaje cobrado).")}

        <div className="grid gap-3 sm:grid-cols-[1fr_140px]">
          <div className="space-y-1.5">
            <Label htmlFor="wa-hk">Palabras para pedir una persona</Label>
            <Input id="wa-hk" value={keywords} onChange={(e) => setKeywords(e.target.value)} placeholder={bot.defaults.handoff_keywords.join(", ")} />
          </div>
          <div className="space-y-1.5">
            <Label htmlFor="wa-hm">Pausa del bot (min)</Label>
            <Input id="wa-hm" type="number" min={5} max={10080} value={form.handoff_minutes} onChange={(e) => setForm({ ...form, handoff_minutes: Number(e.target.value) })} />
          </div>
        </div>
        {text("handoff_text", "Al pasar con una persona", "WhatsApp exige ofrecer siempre una vía para hablar con un humano. El bot calla durante la pausa.")}

        <Button onClick={() => save()} disabled={busy}>{busy ? "Guardando…" : "Guardar cambios"}</Button>
      </div>
    </Card>
  );
}

// ── Reglas ───────────────────────────────────────────────────────────────

function RulesCard({ rules, templates, onChange }: { rules: Rule[]; templates: Template[]; onChange: (r: Rule[]) => void }) {
  const toast = useToast();
  const confirm = useConfirm();
  const [editing, setEditing] = useState<Rule | "new" | null>(null);
  const [template, setTemplate] = useState("");

  async function applyTemplate() {
    const t = templates.find((x) => x.key === template);
    if (!t) return;
    const ok = await confirm({
      title: `¿Usar la plantilla «${t.label}»?`,
      description: `Se añaden estas respuestas: ${t.rules.join(", ")}. Las que ya tengas con el mismo nombre no se tocan. Luego completa los datos entre [corchetes].`,
      confirmLabel: "Añadir respuestas",
    });
    if (!ok) return;
    try {
      onChange(await api<Rule[]>("/whatsapp/rules/template", { method: "POST", body: { template } }));
      setTemplate("");
      toast("success", "Plantilla añadida", "Edita cada respuesta y cambia los [corchetes] por tus datos.");
    } catch (e) {
      toast("error", "No se pudo añadir la plantilla", e instanceof Error ? e.message : undefined);
    }
  }

  async function remove(rule: Rule) {
    const ok = await confirm({ title: `¿Eliminar «${rule.name}»?`, description: "El bot dejará de usar esta respuesta.", confirmLabel: "Eliminar", destructive: true });
    if (!ok) return;
    try {
      await api(`/whatsapp/rules/${rule.id}`, { method: "DELETE" });
      onChange(rules.filter((r) => r.id !== rule.id));
    } catch (e) {
      toast("error", "No se pudo eliminar", e instanceof Error ? e.message : undefined);
    }
  }

  async function toggle(rule: Rule, enabled: boolean) {
    try {
      const saved = await api<Rule>(`/whatsapp/rules/${rule.id}`, { method: "PATCH", body: { enabled } });
      onChange(rules.map((r) => (r.id === rule.id ? saved : r)));
    } catch (e) {
      toast("error", "No se pudo cambiar", e instanceof Error ? e.message : undefined);
    }
  }

  return (
    <Card title="Respuestas automáticas" action={<Button size="sm" onClick={() => setEditing("new")}><Plus className="size-3.5" /> Nueva</Button>}>
      <p className="mb-3 text-sm text-muted-foreground">
        Cada regla es una opción del menú y una respuesta. Se activa si el mensaje contiene una palabra clave o el nombre de la regla, o si el cliente
        pulsa su botón. Las 9 primeras forman el menú (botones si son 1-2, lista numerada si son más; el cliente también puede escribir el número), y
        siempre se añade «Hablar con asesor». Cada respuesta incluye un botón «Ver opciones» para volver al menú.
      </p>
      <div className="mb-3 flex flex-wrap items-center gap-2 rounded-xl bg-background p-3">
        <Label htmlFor="wa-template" className="text-sm">Empezar con una plantilla</Label>
        <select id="wa-template" className="ui-control w-auto py-1" value={template} onChange={(e) => setTemplate(e.target.value)}>
          <option value="">Elige tu tipo de negocio…</option>
          {templates.map((t) => (
            <option key={t.key} value={t.key}>{t.label}</option>
          ))}
        </select>
        <Button size="sm" variant="ghost" disabled={!template} onClick={applyTemplate}>Añadir</Button>
      </div>
      {editing === "new" && <RuleForm onCancel={() => setEditing(null)} onSaved={(r) => { onChange([...rules, r]); setEditing(null); }} />}
      {rules.length === 0 && editing !== "new" ? (
        <p className="rounded-xl bg-background p-4 text-center text-sm text-muted-foreground">
          Aún no hay respuestas. Crea la primera: por ejemplo «Precios», «Horario» o «Ubicación».
        </p>
      ) : (
        <ul className="space-y-2">
          {rules.map((r) =>
            editing !== "new" && editing?.id === r.id ? (
              <li key={r.id}>
                <RuleForm rule={r} onCancel={() => setEditing(null)} onSaved={(saved) => { onChange(rules.map((x) => (x.id === saved.id ? saved : x))); setEditing(null); }} />
              </li>
            ) : (
              <li key={r.id} className="flex items-start gap-3 rounded-xl bg-background p-3">
                <div className="min-w-0 flex-1">
                  <button type="button" onClick={() => setEditing(r)} className="text-left">
                    <p className="text-sm font-medium">{r.name}</p>
                    <p className="line-clamp-2 text-xs text-muted-foreground">{r.reply_text}</p>
                  </button>
                  {!!r.keywords?.length && <p className="mt-1 truncate text-[11px] text-muted-foreground">Palabras: {r.keywords.join(", ")}</p>}
                </div>
                <Switch size="sm" checked={r.enabled} onCheckedChange={(v) => toggle(r, v)} aria-label={`Activar ${r.name}`} />
                <button onClick={() => remove(r)} aria-label={`Eliminar ${r.name}`} className="p-1 text-muted-foreground hover:text-error">
                  <Trash2 className="size-4" />
                </button>
              </li>
            ),
          )}
        </ul>
      )}
    </Card>
  );
}

function RuleForm({ rule, onCancel, onSaved }: { rule?: Rule; onCancel: () => void; onSaved: (r: Rule) => void }) {
  const toast = useToast();
  const [name, setName] = useState(rule?.name ?? "");
  const [keywords, setKeywords] = useState((rule?.keywords ?? []).join(", "));
  const [reply, setReply] = useState(rule?.reply_text ?? "");
  const [buttons, setButtons] = useState((rule?.buttons ?? []).join(", "));
  const [media, setMedia] = useState(rule?.media_url ?? "");
  const [busy, setBusy] = useState(false);

  async function submit(e: FormEvent) {
    e.preventDefault();
    const btns = list(buttons);
    if (btns.length > 3 || btns.some((b) => b.length > 20)) {
      toast("error", "Botones no válidos", "Máximo 3 botones de hasta 20 caracteres.");
      return;
    }
    setBusy(true);
    try {
      const body = { name: name.trim(), keywords: list(keywords), reply_text: reply.trim(), buttons: btns, media_url: media.trim() || null };
      onSaved(rule ? await api<Rule>(`/whatsapp/rules/${rule.id}`, { method: "PATCH", body }) : await api<Rule>("/whatsapp/rules", { method: "POST", body }));
    } catch (err) {
      toast("error", "No se pudo guardar", err instanceof Error ? err.message : undefined);
    } finally {
      setBusy(false);
    }
  }

  return (
    <form onSubmit={submit} className="mb-3 space-y-3 rounded-xl border border-border p-3">
      <div className="grid gap-3 sm:grid-cols-2">
        <div className="space-y-1.5">
          <Label htmlFor="r-name">Nombre (texto del botón)</Label>
          <Input id="r-name" required maxLength={60} value={name} onChange={(e) => setName(e.target.value)} placeholder="Precios" />
        </div>
        <div className="space-y-1.5">
          <Label htmlFor="r-kw">Palabras clave (separadas por coma)</Label>
          <Input id="r-kw" value={keywords} onChange={(e) => setKeywords(e.target.value)} placeholder="precio, costo, cuánto cuesta" />
        </div>
      </div>
      <div className="space-y-1.5">
        <Label htmlFor="r-reply">Respuesta</Label>
        <Textarea id="r-reply" required rows={3} maxLength={1024} value={reply} onChange={(e) => setReply(e.target.value)} placeholder="Nuestros planes empiezan desde…" />
      </div>
      <div className="space-y-1.5">
        <Label htmlFor="r-btn">Botones de seguimiento (opcional, hasta 3)</Label>
        <Input id="r-btn" value={buttons} onChange={(e) => setButtons(e.target.value)} placeholder="Comprar, Hablar con asesor" />
        <p className="text-[11px] text-muted-foreground">Si un botón tiene el nombre de otra regla (o «asesor»), al pulsarlo el bot responde con esa regla.</p>
      </div>
      <div className="space-y-1.5">
        <Label>Imagen o PDF (opcional)</Label>
        <ImageUpload value={media} onChange={setMedia} label="imagen" />
        <p className="text-[11px] text-muted-foreground">Sube una imagen o pega el enlace público (https) de una imagen o un PDF, por ejemplo tu menú o catálogo. Va en el mismo mensaje que la respuesta.</p>
      </div>
      <div className="flex gap-2">
        <Button type="submit" size="sm" disabled={busy}>{busy ? "Guardando…" : "Guardar"}</Button>
        <Button type="button" size="sm" variant="ghost" onClick={onCancel}>Cancelar</Button>
      </div>
    </form>
  );
}

// ── Simulador ────────────────────────────────────────────────────────────

function Simulator() {
  const toast = useToast();
  const [lines, setLines] = useState<ChatLine[]>([]);
  const [state, setState] = useState<Record<string, string | null>>({});
  const [text, setText] = useState("");
  const [busy, setBusy] = useState(false);
  const end = useRef<HTMLDivElement>(null);

  // Con llaves: scrollIntoView ya devuelve una promesa en Chrome y React la tomaría como función de limpieza.
  useEffect(() => {
    end.current?.scrollIntoView({ block: "end" });
  }, [lines]);

  async function send(t: string, replyId?: string) {
    if (!t.trim() || busy) return;
    setBusy(true);
    setLines((l) => [...l, { from: "user", text: t }]);
    setText("");
    try {
      const r = await api<{ replies: Reply[]; state: Record<string, string | null>; matched: string }>("/whatsapp/bot/simulate", {
        method: "POST",
        body: { text: t, reply_id: replyId ?? null, state },
      });
      setState(r.state);
      setLines((l) => [...l, ...(r.replies.length ? r.replies.map((reply) => ({ from: "bot" as const, reply })) : [{ from: "bot" as const, text: "(El bot está en pausa: una persona atiende este chat.)" }])]);
    } catch (e) {
      toast("error", "No se pudo simular", e instanceof Error ? e.message : undefined);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Card title="Probar el bot" action={<Button size="icon-sm" variant="ghost" aria-label="Reiniciar conversación" onClick={() => { setLines([]); setState({}); }}><RotateCcw className="size-4" /></Button>}>
      <p className="mb-3 text-xs text-muted-foreground">Escribe como si fueras un cliente. No envía nada por WhatsApp; usa tus reglas y textos guardados.</p>
      <div className="flex h-[420px] flex-col rounded-xl bg-[#0b141a] p-3">
        <div className="flex-1 space-y-2 overflow-y-auto pr-1">
          {lines.length === 0 && (
            <p className="mt-16 text-center text-xs text-white/40">
              <Bot className="mx-auto mb-2 size-6" />
              Escribe «hola» para empezar
            </p>
          )}
          {lines.map((l, i) => (
            <Bubble key={i} line={l} onPick={(title, id) => send(title, id)} />
          ))}
          <div ref={end} />
        </div>
        <form onSubmit={(e) => { e.preventDefault(); void send(text); }} className="mt-2 flex gap-2">
          <input
            value={text}
            onChange={(e) => setText(e.target.value)}
            placeholder="Mensaje"
            aria-label="Mensaje de prueba"
            className="min-w-0 flex-1 rounded-full bg-[#202c33] px-4 py-2 text-sm text-white outline-none placeholder:text-white/40"
          />
          <button type="submit" disabled={busy || !text.trim()} aria-label="Enviar" className="flex size-9 items-center justify-center rounded-full bg-[#25D366] text-black disabled:opacity-40">
            <Send className="size-4" />
          </button>
        </form>
      </div>
    </Card>
  );
}

function Bubble({ line, onPick }: { line: ChatLine; onPick: (title: string, id: string) => void }) {
  const mine = line.from === "user";
  const base = `max-w-[85%] whitespace-pre-line rounded-xl px-3 py-2 text-[13px] leading-snug text-white ${mine ? "ml-auto bg-[#005c4b]" : "bg-[#202c33]"}`;
  const r = line.reply;
  if (!r) return <div className={base}>{line.text}</div>;
  if (r.type === "text") return <div className={base}>{r.text.body}</div>;
  if (r.type === "image" || r.type === "document") {
    return (
      <div className={base}>
        <Attachment kind={r.type} media={r.type === "image" ? r.image : r.document} />
        {(r.type === "image" ? r.image : r.document).caption}
      </div>
    );
  }

  const options = r.interactive.type === "button"
    ? (r.interactive.action.buttons ?? []).map((b) => b.reply)
    : (r.interactive.action.sections?.[0]?.rows ?? []);
  const header = r.interactive.header;
  const headerMedia = header?.type === "image" ? header.image : header?.document;
  return (
    <div className="max-w-[85%] space-y-1">
      <div className={`${base} max-w-full`}>
        {header && headerMedia && <Attachment kind={header.type} media={headerMedia} />}
        {r.interactive.body.text}
      </div>
      <div className="space-y-1">
        {options.map((o) => (
          <button key={o.id} type="button" onClick={() => onPick(o.title, o.id)} className="block w-full rounded-xl bg-[#202c33] px-3 py-1.5 text-center text-[13px] text-[#53bdeb] hover:bg-[#2a3942]">
            {o.title}
          </button>
        ))}
      </div>
    </div>
  );
}

function Attachment({ kind, media }: { kind: "image" | "document"; media: Media }) {
  if (kind === "image") {
    // eslint-disable-next-line @next/next/no-img-element -- vista previa de una URL externa cualquiera
    return <img src={media.link} alt="" className="mb-1.5 max-h-48 w-full rounded-lg object-cover" />;
  }
  return (
    <a href={media.link} target="_blank" rel="noreferrer" className="mb-1.5 flex items-center gap-2 rounded-lg bg-black/20 p-2 text-[#53bdeb]">
      <FileText className="size-4 shrink-0" />
      <span className="truncate">{media.filename || "documento.pdf"}</span>
    </a>
  );
}
