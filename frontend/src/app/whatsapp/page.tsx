"use client";

import { FormEvent, useEffect, useRef, useState } from "react";
import { Bot, Check, Copy, MessageCircle, Plus, RotateCcw, Send, Trash2 } from "lucide-react";
import { api } from "@/lib/api";
import { useToast } from "@/components/Toaster";
import { useConfirm } from "@/components/ConfirmDialog";
import Card from "@/components/Card";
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
type Rule = { id: number; name: string; enabled: boolean; keywords: string[] | null; reply_text: string; buttons: string[] | null };
type Data = {
  connection: { connected: boolean; phone?: string; name?: string; phone_number_id?: string; waba_id?: string };
  webhook: { url: string; verify_token: string };
  bot: BotConfig;
  rules: Rule[];
};
type Reply =
  | { type: "text"; text: { body: string } }
  | {
      type: "interactive";
      interactive: {
        type: "button" | "list";
        body: { text: string };
        action: { buttons?: { reply: { id: string; title: string } }[]; sections?: { rows: { id: string; title: string }[] }[] };
      };
    };
type ChatLine = { from: "user" | "bot"; reply?: Reply; text?: string };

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
        <BotCard bot={data.bot} onSaved={(bot) => setData({ ...data, bot })} />
        <RulesCard rules={data.rules} onChange={(rules) => setData({ ...data, rules })} />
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

        {text("welcome_text", "Bienvenida", "Al primer mensaje (o tras 24 h sin escribir). Se muestran tus reglas como menú.")}
        {text("fallback_text", "Cuando no entiende", "Si el mensaje no coincide con ninguna regla. También muestra el menú.")}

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
        {text("away_text", "Aviso fuera de horario", "Se envía junto con la respuesta del bot.")}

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

function RulesCard({ rules, onChange }: { rules: Rule[]; onChange: (r: Rule[]) => void }) {
  const toast = useToast();
  const confirm = useConfirm();
  const [editing, setEditing] = useState<Rule | "new" | null>(null);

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
        pulsa su botón. Con 1-3 reglas el menú son botones; con 4-10, una lista.
      </p>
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
      const body = { name: name.trim(), keywords: list(keywords), reply_text: reply.trim(), buttons: btns };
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

  useEffect(() => end.current?.scrollIntoView({ block: "end" }), [lines]);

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

  const options = r.interactive.type === "button"
    ? (r.interactive.action.buttons ?? []).map((b) => b.reply)
    : (r.interactive.action.sections?.[0]?.rows ?? []);
  return (
    <div className="max-w-[85%] space-y-1">
      <div className={`${base} max-w-full`}>{r.interactive.body.text}</div>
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
