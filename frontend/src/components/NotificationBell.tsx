"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import Link from "next/link";
import { AlertCircle, AlertTriangle, Bell, CalendarClock, CheckCircle2, Link2, MessageCircle, RefreshCw } from "lucide-react";
import { api } from "@/lib/api";
import { useAuth } from "@/context/AuthContext";
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from "@/components/ui/dropdown-menu";
import type { Campaign, ScheduledPost } from "@/lib/types";

type Notice = { id: string; icon: typeof Bell; color: string; title: string; text: string; at: number; href: string };

const SEEN_KEY = "teko_notif_seen";
const DAY = 24 * 60 * 60 * 1000;

type WaChat = { id: number; name: string | null; phone: string | null; handoff_at: string | null; last_message?: { body: string } | null };

function readSeen(): string[] {
  try {
    return JSON.parse(localStorage.getItem(SEEN_KEY) ?? "[]");
  } catch {
    return [];
  }
}

function ago(ms: number, now: number) {
  const m = Math.round((now - ms) / 60000);
  if (m < 1) return "ahora";
  if (m < 60) return `hace ${m} min`;
  if (m < 1440) return `hace ${Math.round(m / 60)} h`;
  return `hace ${Math.round(m / 1440)} d`;
}

function inFuture(ms: number, now: number) {
  const m = Math.round((ms - now) / 60000);
  return m < 60 ? `en ${Math.max(m, 1)} min` : `en ${Math.round(m / 60)} h`;
}

/** Lo que hará fallar la publicación si nadie lo corrige antes. */
function publishProblem(p: ScheduledPost): string | null {
  const n = p.media_urls?.length ?? 0;
  if (p.type !== "text" && n === 0) return "No tiene imagen ni video.";
  if (p.type === "carousel" && n < 2) return "Un carrusel necesita al menos 2 láminas.";
  if (p.type === "carousel" && n > 10) return "Un carrusel admite máximo 10 láminas.";
  if ((p.caption?.length ?? 0) > 2200) return "El texto supera los 2.200 caracteres.";
  if ((p.caption?.match(/#[\p{L}\d_]+/gu)?.length ?? 0) > 30) return "Tiene más de 30 hashtags.";
  return null;
}

/** Días naturales hasta una fecha YYYY-MM-DD (0 = hoy). */
const daysUntil = (date: string, now: number) => {
  const today = new Date(now);
  today.setHours(0, 0, 0, 0);
  return Math.round((new Date(`${date.slice(0, 10)}T00:00:00`).getTime() - today.getTime()) / DAY);
};

const snippet = (p: ScheduledPost) => p.caption?.trim().slice(0, 60) || "Post sin texto";

/** Avisos calculados con los datos del sistema: fallos, próximas publicaciones, publicaciones recientes y conexión. */
export default function NotificationBell() {
  const { status } = useAuth();
  const [posts, setPosts] = useState<ScheduledPost[]>([]);
  const [campaigns, setCampaigns] = useState<Campaign[]>([]);
  const [waChats, setWaChats] = useState<WaChat[]>([]);
  const [seen, setSeen] = useState<string[]>(() => (typeof window === "undefined" ? [] : readSeen()));
  const [now, setNow] = useState(0); // se fija al refrescar: así el render no depende del reloj

  const refresh = useCallback(() => {
    Promise.all([
      api<ScheduledPost[]>("/scheduled-posts"),
      api<Campaign[]>("/campaigns").catch(() => [] as Campaign[]),
      api<WaChat[]>("/whatsapp/conversations").catch(() => [] as WaChat[]),
    ])
      .then(([p, c, w]) => {
        setPosts(p);
        setCampaigns(c);
        setWaChats(w);
        setNow(Date.now());
      })
      .catch(() => {});
  }, []);

  useEffect(() => {
    refresh();
    const t = setInterval(refresh, 60000);
    return () => clearInterval(t);
  }, [refresh]);

  const notices = useMemo<Notice[]>(() => {
    const out: Notice[] = [];

    if (status && !status.instagram.connected && !status.facebook.connected) {
      out.push({ id: "connect", icon: Link2, color: "#d9a47a", title: "Conecta tus cuentas", text: "Enlaza Instagram o Facebook para publicar y ver tus mensajes.", at: now, href: "/settings" });
    }

    // Clientes de WhatsApp que pidieron una persona y nadie les ha respondido.
    for (const w of waChats) {
      if (w.handoff_at) {
        out.push({ id: `wa-handoff-${w.id}-${w.handoff_at}`, icon: MessageCircle, color: "#25D366", title: `${w.name || w.phone || "Un cliente"} quiere hablar con una persona`, text: w.last_message?.body || "Respóndele desde el bot de WhatsApp.", at: new Date(w.handoff_at).getTime(), href: `/whatsapp?chat=${w.id}` });
      }
    }

    for (const p of posts) {
      const updated = new Date(p.updated_at).getTime();
      const when = p.scheduled_at ? new Date(p.scheduled_at).getTime() : 0;
      const problem = p.status === "pending" && when - now < DAY ? publishProblem(p) : null;
      if (problem) {
        out.push({ id: `blocked-${p.id}-${p.updated_at}`, icon: AlertTriangle, color: "#f0716a", title: "Este post no se podrá publicar", text: problem, at: when, href: `/feed?post=${p.id}` });
      } else if (p.status === "pending" && (p.attempts ?? 0) > 0) {
        out.push({ id: `retry-${p.id}-${p.attempts}`, icon: RefreshCw, color: "#e5c26b", title: `Reintentando publicar (intento ${(p.attempts ?? 0) + 1} de 4)`, text: "Instagram falló por un error temporal. Lo vuelvo a intentar solo.", at: updated, href: `/feed?post=${p.id}` });
      } else if (p.status === "failed") {
        out.push({ id: `failed-${p.id}-${p.updated_at}`, icon: AlertCircle, color: "#f0716a", title: "No se pudo publicar", text: p.error_message || snippet(p), at: updated, href: `/feed?post=${p.id}` });
      } else if (p.status === "pending" && when > now && when - now < DAY) {
        out.push({ id: `soon-${p.id}-${p.scheduled_at}`, icon: CalendarClock, color: "#d9a47a", title: `Se publica ${inFuture(when, now)}`, text: snippet(p), at: now, href: `/feed?post=${p.id}` });
      } else if (p.status === "published" && now - updated < DAY) {
        out.push({ id: `done-${p.id}`, icon: CheckCircle2, color: "#6fcf97", title: "Publicado", text: snippet(p), at: updated, href: "/posts" });
      }
    }

    // Campañas que empiezan o terminan pronto sin estar listas.
    for (const c of campaigns) {
      const inC = posts.filter((p) => p.campaign_id === c.id);
      const startsIn = c.starts_on ? daysUntil(c.starts_on, now) : null;
      const endsIn = c.ends_on ? daysUntil(c.ends_on, now) : null;
      if (startsIn !== null && startsIn >= 0 && startsIn <= 3 && !inC.some((p) => p.status === "pending" || p.status === "published")) {
        out.push({ id: `camp-start-${c.id}-${c.starts_on}`, icon: CalendarClock, color: "#d9a47a", title: `«${c.name}» ${startsIn === 0 ? "empieza hoy" : `empieza en ${startsIn} día(s)`}`, text: "Aún no tiene posts programados.", at: now, href: `/feed?campaign=${c.id}` });
      }
      const drafts = inC.filter((p) => p.status === "draft").length;
      if (endsIn !== null && endsIn >= 0 && endsIn <= 3 && drafts > 0) {
        out.push({ id: `camp-end-${c.id}-${c.ends_on}-${drafts}`, icon: AlertTriangle, color: "#e5c26b", title: `«${c.name}» ${endsIn === 0 ? "termina hoy" : `termina en ${endsIn} día(s)`}`, text: `Quedan ${drafts} borrador(es) sin programar.`, at: now, href: `/feed?campaign=${c.id}` });
      }
    }
    return out.sort((a, b) => b.at - a.at).slice(0, 15);
  }, [posts, campaigns, waChats, status, now]);

  const unread = notices.filter((n) => !seen.includes(n.id)).length;

  function markSeen(ids: string[]) {
    const next = [...new Set([...seen, ...ids])].slice(-200);
    setSeen(next);
    try {
      localStorage.setItem(SEEN_KEY, JSON.stringify(next));
    } catch {}
  }

  return (
    <DropdownMenu onOpenChange={(o) => o && refresh()}>
      <DropdownMenuTrigger asChild>
        <button className="relative flex size-10 items-center justify-center rounded-full text-muted-foreground transition-colors hover:bg-muted hover:text-foreground" aria-label={`Notificaciones${unread ? `, ${unread} sin leer` : ""}`}>
          <Bell className="size-4" strokeWidth={1.75} />
          {unread > 0 && (
            <span className="absolute right-1.5 top-1.5 flex min-w-4 items-center justify-center rounded-full bg-[#f0716a] px-1 text-[10px] font-semibold leading-4 text-white">
              {unread > 9 ? "9+" : unread}
            </span>
          )}
        </button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" className="w-80 rounded-2xl p-1.5">
        <DropdownMenuLabel className="flex items-center justify-between font-normal">
          <span className="text-sm font-medium">Notificaciones</span>
          {unread > 0 && (
            <button className="text-xs text-muted-foreground hover:text-foreground" onClick={() => markSeen(notices.map((n) => n.id))}>
              Marcar todo como leído
            </button>
          )}
        </DropdownMenuLabel>
        <DropdownMenuSeparator />
        {notices.length === 0 ? (
          <p className="px-3 py-6 text-center text-sm text-muted-foreground">No tienes avisos nuevos.</p>
        ) : (
          <div className="max-h-96 overflow-y-auto">
            {notices.map((n) => {
              const isNew = !seen.includes(n.id);
              return (
                <DropdownMenuItem key={n.id} asChild>
                  <Link href={n.href} onClick={() => markSeen([n.id])} className="flex items-start gap-3 rounded-xl px-3 py-2.5">
                    <n.icon className="mt-0.5 size-4 shrink-0" style={{ color: n.color }} strokeWidth={1.75} />
                    <span className="min-w-0 flex-1">
                      <span className={`block text-sm ${isNew ? "font-semibold" : ""}`}>{n.title}</span>
                      <span className="block truncate text-xs text-muted-foreground">{n.text}</span>
                      <span className="block text-[11px] text-muted-foreground/70">{ago(n.at, now)}</span>
                    </span>
                    {isNew && <span className="mt-1.5 size-2 shrink-0 rounded-full bg-primary" aria-hidden />}
                  </Link>
                </DropdownMenuItem>
              );
            })}
          </div>
        )}
      </DropdownMenuContent>
    </DropdownMenu>
  );
}
