"use client";

import { useEffect, useState } from "react";
import { Bot, Check, Copy, KeyRound, Trash2 } from "lucide-react";
import { api, getApiBaseUrl } from "@/lib/api";
import { useToast } from "@/components/Toaster";
import { useConfirm } from "@/components/ConfirmDialog";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";

type McpToken = { id: number; name: string; last_used_at: string | null; created_at: string };
type Client = "claude-code" | "claude-desktop" | "cursor";

const when = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString("es", { day: "numeric", month: "short", year: "numeric" }) : "nunca");

function snippet(client: Client, url: string, token: string) {
  if (client === "claude-code") return `claude mcp add --transport http teko-social ${url} --header "Authorization: Bearer ${token}"`;
  const json =
    client === "claude-desktop"
      ? { mcpServers: { "teko-social": { command: "npx", args: ["-y", "mcp-remote", url, "--header", `Authorization: Bearer ${token}`] } } }
      : { mcpServers: { "teko-social": { url, headers: { Authorization: `Bearer ${token}` } } } };
  return JSON.stringify(json, null, 2);
}

const CLIENTS: { id: Client; label: string; where: string }[] = [
  { id: "claude-code", label: "Claude Code", where: "Pégalo en la terminal." },
  { id: "claude-desktop", label: "Claude Desktop", where: "Ajustes > Desarrollador > Editar configuración (claude_desktop_config.json). Requiere Node.js." },
  { id: "cursor", label: "Cursor / otras IA", where: "Archivo mcp.json de Cursor, Windsurf, VS Code u otro cliente MCP con soporte HTTP." },
];

/** Conecta Claude u otra IA al sistema por MCP con un token personal revocable. */
export default function McpCard() {
  const toast = useToast();
  const confirm = useConfirm();
  const url = `${getApiBaseUrl()}/api/mcp`;
  const [tokens, setTokens] = useState<McpToken[] | null>(null);
  const [name, setName] = useState("Claude");
  const [fresh, setFresh] = useState<string | null>(null);
  const [client, setClient] = useState<Client>("claude-code");
  const [busy, setBusy] = useState(false);
  const [copied, setCopied] = useState(false);

  useEffect(() => {
    api<{ tokens: McpToken[] }>("/mcp/tokens").then((r) => setTokens(r.tokens)).catch(() => setTokens([]));
  }, []);

  async function create() {
    setBusy(true);
    try {
      const r = await api<{ token: string; id: number }>("/mcp/tokens", { method: "POST", body: { name: name.trim() || "IA" } });
      setFresh(r.token);
      setTokens((cur) => [{ id: r.id, name: name.trim() || "IA", last_used_at: null, created_at: new Date().toISOString() }, ...(cur ?? [])]);
    } catch (e) {
      toast("error", "No se pudo crear la conexión", e instanceof Error ? e.message : undefined);
    } finally {
      setBusy(false);
    }
  }

  async function revoke(t: McpToken) {
    const ok = await confirm({
      title: `¿Desconectar «${t.name}»?`,
      description: "La IA que use este token dejará de tener acceso de inmediato. Puedes crear otro cuando quieras.",
      confirmLabel: "Desconectar",
      destructive: true,
    });
    if (!ok) return;
    try {
      await api(`/mcp/tokens/${t.id}`, { method: "DELETE" });
      setTokens((cur) => (cur ?? []).filter((x) => x.id !== t.id));
      toast("success", "Conexión revocada", t.name);
    } catch (e) {
      toast("error", "No se pudo revocar", e instanceof Error ? e.message : undefined);
    }
  }

  async function copy(text: string) {
    try {
      await navigator.clipboard.writeText(text);
      setCopied(true);
      setTimeout(() => setCopied(false), 1800);
    } catch {
      toast("error", "No se pudo copiar", "Selecciona el texto y cópialo a mano.");
    }
  }

  const active = CLIENTS.find((c) => c.id === client)!;
  const code = snippet(client, url, fresh ?? "TU_TOKEN");

  return (
    <div className="space-y-4">
      <p className="text-sm text-muted-foreground">
        Conecta Claude u otra IA para que planifique, programe y responda por ti con lenguaje natural: «programa los borradores de la campaña X
        de lunes a viernes a las 7 pm», «resume los mensajes sin responder».
      </p>

      <div className="flex flex-wrap items-center gap-2 rounded-xl bg-background p-3 text-xs">
        <span className="text-muted-foreground">Servidor MCP</span>
        <code className="min-w-0 flex-1 truncate font-mono">{url}</code>
      </div>

      {fresh ? (
        <div className="space-y-3 rounded-xl border border-border p-3">
          <p className="flex items-center gap-2 text-sm font-medium">
            <KeyRound className="size-4" /> Copia tu token ahora: no se volverá a mostrar.
          </p>
          <div className="pill-track" role="tablist" aria-label="Cliente de IA">
            {CLIENTS.map((c) => (
              <button key={c.id} role="tab" data-active={client === c.id} aria-selected={client === c.id} onClick={() => setClient(c.id)}>
                {c.label}
              </button>
            ))}
          </div>
          <p className="text-xs text-muted-foreground">{active.where}</p>
          <div className="relative">
            <pre className="max-h-56 overflow-auto rounded-lg bg-background p-3 pr-12 font-mono text-[11.5px] leading-relaxed whitespace-pre-wrap break-all">{code}</pre>
            <Button size="icon-sm" variant="ghost" className="absolute right-2 top-2" onClick={() => copy(code)} aria-label="Copiar configuración">
              {copied ? <Check className="size-4" /> : <Copy className="size-4" />}
            </Button>
          </div>
          <Button variant="outline" size="sm" onClick={() => setFresh(null)}>
            Listo, ya lo guardé
          </Button>
        </div>
      ) : (
        <div className="flex flex-wrap gap-2">
          <Input value={name} onChange={(e) => setName(e.target.value)} maxLength={60} placeholder="Nombre (ej. Claude de mi Mac)" className="min-w-0 flex-1" aria-label="Nombre de la conexión" />
          <Button onClick={create} disabled={busy}>
            <Bot className="size-4" />
            {busy ? "Creando…" : "Conectar una IA"}
          </Button>
        </div>
      )}

      {tokens && tokens.length > 0 && (
        <ul className="space-y-2">
          {tokens.map((t) => (
            <li key={t.id} className="flex items-center gap-3 rounded-xl bg-background p-3">
              <Bot className="size-5 shrink-0 text-muted-foreground" strokeWidth={1.75} />
              <div className="min-w-0 flex-1">
                <p className="truncate text-sm font-medium">{t.name}</p>
                <p className="text-xs text-muted-foreground">Último uso: {when(t.last_used_at)}</p>
              </div>
              <button onClick={() => revoke(t)} aria-label={`Desconectar ${t.name}`} className="p-1.5 text-muted-foreground hover:text-error">
                <Trash2 className="size-4" />
              </button>
            </li>
          ))}
        </ul>
      )}

      <p className="text-[11px] text-muted-foreground">
        El token da acceso a tu cuenta: no lo compartas. La IA pide confirmación antes de publicar o borrar.
      </p>
    </div>
  );
}
