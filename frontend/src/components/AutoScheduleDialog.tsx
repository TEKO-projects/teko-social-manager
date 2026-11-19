"use client";

import { useState } from "react";
import { CalendarClock, Plus, Sparkles, X } from "lucide-react";
import { api } from "@/lib/api";
import type { Campaign, ScheduledPost } from "@/lib/types";
import { useToast } from "@/components/Toaster";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";

type Plan = { plan: { id: number; scheduled_at: string }[]; times: string[]; times_source: "manual" | "audience" | "default"; note?: string };

const DAYS = ["D", "L", "M", "X", "J", "V", "S"]; // 0 = domingo, como en el backend
const DAY_NAMES = ["domingo", "lunes", "martes", "miércoles", "jueves", "viernes", "sábado"];
const tomorrow = () => {
  const d = new Date();
  d.setDate(d.getDate() + 1);
  return d.toLocaleDateString("en-CA"); // YYYY-MM-DD en hora local
};
const fmt = (iso: string) => new Date(iso).toLocaleString("es", { weekday: "short", day: "numeric", month: "short", hour: "2-digit", minute: "2-digit" });

/** Reparte los borradores en el calendario: días y horas fijas, o las mejores horas de la audiencia. */
export default function AutoScheduleDialog({
  posts,
  campaign,
  igConnected,
  onDone,
}: {
  posts: ScheduledPost[];
  campaign: Campaign | null;
  igConnected: boolean;
  onDone: () => void;
}) {
  const toast = useToast();
  const [open, setOpen] = useState(false);
  const [start, setStart] = useState(tomorrow);
  const [days, setDays] = useState<number[]>([1, 2, 3, 4, 5]);
  const [times, setTimes] = useState<string[]>(["10:00", "19:00"]);
  const [best, setBest] = useState(igConnected);
  const [plan, setPlan] = useState<Plan | null>(null);
  const [busy, setBusy] = useState(false);

  // Mismo criterio que el servidor: borradores con imagen, en el orden del feed.
  const drafts = posts.filter((p) => p.status === "draft" && (campaign ? p.campaign_id === campaign.id : true));
  const ready = drafts.filter((p) => p.type === "text" || ((p.media_urls?.length ?? 0) > 0 && (p.type !== "carousel" || (p.media_urls?.length ?? 0) > 1)));
  const byId = new Map(posts.map((p) => [p.id, p]));

  const body = (dry: boolean) => ({
    post_ids: ready.map((p) => p.id),
    start_date: start,
    days_of_week: days,
    times,
    best_times: best,
    timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
    dry_run: dry,
  });

  async function preview() {
    setBusy(true);
    try {
      setPlan(await api<Plan>("/scheduled-posts/auto-schedule", { method: "POST", body: body(true) }));
    } catch (e) {
      toast("error", "No se pudo calcular el plan", e instanceof Error ? e.message : undefined);
    } finally {
      setBusy(false);
    }
  }

  async function apply() {
    setBusy(true);
    try {
      const r = await api<Plan>("/scheduled-posts/auto-schedule", { method: "POST", body: body(false) });
      toast("success", `${r.plan.length} post(s) programados`, `Del ${fmt(r.plan[0].scheduled_at)} al ${fmt(r.plan[r.plan.length - 1].scheduled_at)}.`);
      setOpen(false);
      setPlan(null);
      onDone();
    } catch (e) {
      toast("error", "No se pudo programar", e instanceof Error ? e.message : undefined);
    } finally {
      setBusy(false);
    }
  }

  const change = <T,>(setter: (v: T) => void) => (v: T) => {
    setter(v);
    setPlan(null); // cualquier cambio invalida la vista previa
  };
  const toggleDay = (d: number) => change(setDays)(days.includes(d) ? days.filter((x) => x !== d) : [...days, d].sort());

  return (
    <>
      <button
        type="button"
        onClick={() => setOpen(true)}
        disabled={ready.length === 0}
        title={ready.length === 0 ? "No hay borradores con imagen" : undefined}
        className="inline-flex h-10 items-center gap-2 rounded-full border border-border bg-background px-4 text-sm font-medium transition-colors hover:bg-muted disabled:opacity-50"
      >
        <Sparkles className="size-4" />
        Programar automáticamente
      </button>

      <Dialog open={open} onOpenChange={(o) => { setOpen(o); if (!o) setPlan(null); }}>
        <DialogContent className="max-h-[90vh] max-w-lg overflow-y-auto">
          <DialogHeader>
            <DialogTitle>Programar automáticamente</DialogTitle>
            <DialogDescription>
              {ready.length} borrador(es) {campaign ? `de «${campaign.name}»` : "del feed"} se reparten en el calendario en el orden del feed.
              {drafts.length > ready.length && ` ${drafts.length - ready.length} sin imagen se dejan fuera.`}
            </DialogDescription>
          </DialogHeader>

          <div className="space-y-4">
            <label className="block space-y-1.5">
              <span className="text-xs font-medium text-muted-foreground">Empezar el</span>
              <input type="date" className="ui-control" value={start} min={new Date().toLocaleDateString("en-CA")} onChange={(e) => change(setStart)(e.target.value)} />
            </label>

            <div className="space-y-1.5">
              <span className="text-xs font-medium text-muted-foreground">Días</span>
              <div className="flex gap-1.5">
                {DAYS.map((d, i) => (
                  <button
                    key={i}
                    type="button"
                    onClick={() => toggleDay(i)}
                    aria-pressed={days.includes(i)}
                    aria-label={DAY_NAMES[i]}
                    className={`size-9 rounded-full text-sm font-medium transition-colors ${days.includes(i) ? "bg-primary text-primary-foreground" : "bg-muted text-muted-foreground hover:text-foreground"}`}
                  >
                    {d}
                  </button>
                ))}
              </div>
            </div>

            {igConnected && (
              <label className="flex cursor-pointer items-start gap-2.5 rounded-xl bg-background p-3">
                <input type="checkbox" checked={best} onChange={(e) => change(setBest)(e.target.checked)} className="mt-0.5" />
                <span className="text-sm">
                  <span className="font-medium">Usar las mejores horas de mi audiencia</span>
                  <span className="block text-xs text-muted-foreground">Las horas en que más seguidores tuyos están en línea. Si Instagram no tiene datos, uso las horas de abajo.</span>
                </span>
              </label>
            )}

            <div className="space-y-1.5">
              <span className="text-xs font-medium text-muted-foreground">{best && igConnected ? "Horas de respaldo" : "Horas"}</span>
              <div className="flex flex-wrap items-center gap-2">
                {times.map((t, i) => (
                  <span key={i} className="flex items-center gap-1 rounded-full bg-muted pl-1 pr-2">
                    <input
                      type="time"
                      value={t}
                      onChange={(e) => change(setTimes)(times.map((x, j) => (j === i ? e.target.value : x)))}
                      className="bg-transparent px-2 py-1 text-sm outline-none"
                      aria-label={`Hora ${i + 1}`}
                    />
                    {times.length > 1 && (
                      <button type="button" onClick={() => change(setTimes)(times.filter((_, j) => j !== i))} aria-label="Quitar hora" className="text-muted-foreground hover:text-foreground">
                        <X className="size-3.5" />
                      </button>
                    )}
                  </span>
                ))}
                {times.length < 6 && (
                  <Button type="button" size="sm" variant="ghost" onClick={() => change(setTimes)([...times, "12:00"])}>
                    <Plus className="size-3.5" /> Hora
                  </Button>
                )}
              </div>
            </div>

            {plan && (
              <div className="space-y-2">
                <p className="text-xs text-muted-foreground">
                  {plan.times_source === "audience"
                    ? `Mejores horas de tu audiencia: ${plan.times.join(" y ")}.`
                    : plan.times_source === "default"
                      ? "Instagram aún no tiene datos de tu audiencia: uso tus horas."
                      : null}
                </p>
                <ul className="max-h-60 space-y-1.5 overflow-y-auto pr-1">
                  {plan.plan.map((s) => {
                    const p = byId.get(s.id);
                    return (
                      <li key={s.id} className="flex items-center gap-3 rounded-xl bg-background p-2">
                        {p?.media_urls?.[0] ? (
                          // eslint-disable-next-line @next/next/no-img-element
                          <img src={p.media_urls[0]} alt="" className="size-10 shrink-0 rounded-lg object-cover" />
                        ) : (
                          <span className="size-10 shrink-0 rounded-lg bg-muted" />
                        )}
                        <span className="min-w-0 flex-1 truncate text-sm">{p?.caption?.trim() || "Post sin texto"}</span>
                        <span className="shrink-0 text-xs font-medium tabular-nums">{fmt(s.scheduled_at)}</span>
                      </li>
                    );
                  })}
                </ul>
              </div>
            )}
          </div>

          <DialogFooter>
            <Button variant="outline" onClick={() => setOpen(false)} disabled={busy}>Cancelar</Button>
            {plan ? (
              <Button onClick={apply} disabled={busy}>
                <CalendarClock className="size-4" />
                {busy ? "Programando…" : `Programar ${plan.plan.length} post(s)`}
              </Button>
            ) : (
              <Button onClick={preview} disabled={busy || days.length === 0 || ready.length === 0}>
                {busy ? "Calculando…" : "Ver plan"}
              </Button>
            )}
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  );
}
