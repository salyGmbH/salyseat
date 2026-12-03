import { Component, HostListener, OnInit, ViewChild, computed, inject, signal } from '@angular/core';
import { HttpErrorResponse } from '@angular/common/http';
import { FormsModule } from '@angular/forms';
import { MatIconModule } from '@angular/material/icon';
import { firstValueFrom } from 'rxjs';
import { VenueService } from '../../../services/venue.service';
import { WidgetFunctionalService } from '../../../services/widget-functional.service';
import { TourScene, TourSceneUpdate, TourService, prepareTourImages } from '../../../services/tour.service';
import { TourViewerComponent } from '../../../shared/tour-viewer/tour-viewer.component';
import { TourSceneEditorComponent } from './tour-scene-editor.component';

/** Felder eines Standpunkts, die per "Speichern" übernommen werden (Entwurf). */
const EDITABLE: (keyof TourSceneUpdate)[] = ['name', 'initialYaw', 'initialPitch', 'links', 'tableMarkers', 'isStart'];

/**
 * Einstellungen → Virtueller Rundgang (Add-on "rundgang").
 *
 * Ablauf für den Gastronom:
 *  1. 360°-Fotos pro Raum hochladen (werden im Browser verkleinert, s. prepareTourImages)
 *  2. pro Standpunkt Pfeile zu den Nachbar-Standpunkten setzen (Klick ins Bild)
 *  3. Startblick festlegen, Vorschau ansehen, im Widget einschalten
 *
 * Speichern: Name, Startblick, Einstieg, Pfeile, Tisch-Markierungen und der
 * Widget-Schalter sind ein ENTWURF (`scenes` = Arbeitskopie, `savedScenes` =
 * Serverstand) und werden erst mit "Speichern" übernommen — wie auf der
 * Rechte-Seite. Sofort gespeichert werden nur Datei-Aktionen (Foto hochladen,
 * Standpunkt löschen, Reihenfolge), weil die ohnehin den Server brauchen.
 */
@Component({
  selector: 'app-rundgang',
  standalone: true,
  imports: [FormsModule, MatIconModule, TourSceneEditorComponent, TourViewerComponent],
  templateUrl: './rundgang.component.html',
  styleUrl: './rundgang.component.scss',
})
export class RundgangComponent implements OnInit {
  private readonly tourSvc   = inject(TourService);
  private readonly venueSvc  = inject(VenueService);
  private readonly widgetSvc = inject(WidgetFunctionalService);

  @ViewChild(TourSceneEditorComponent) private editor?: TourSceneEditorComponent;

  readonly venues = computed(() => this.venueSvc.venues().filter(v => v.active));
  readonly venueId  = signal<string | null>(null);
  /** Arbeitskopie (inkl. ungespeicherter Änderungen) */
  readonly scenes   = signal<TourScene[]>([]);
  /** Stand auf dem Server */
  private readonly savedScenes = signal<TourScene[]>([]);
  readonly selectedId = signal<string | null>(null);
  readonly selected = computed(() => this.scenes().find(s => s.id === this.selectedId()) ?? null);
  readonly sceneNames = computed(() => Object.fromEntries(this.scenes().map(s => [s.id, s.name])));

  readonly loading   = signal(true);
  readonly busy      = signal(false);
  readonly saving    = signal(false);
  readonly saved     = signal(false);
  readonly uploading = signal<string | null>(null);   // Statustext während Upload
  readonly error     = signal<string | null>(null);
  readonly notice    = signal<string | null>(null);
  readonly dragOver  = signal(false);

  /**
   * Platzier-Modus: als Nächstes wird per Klick ins Panorama ein Pfeil (zu einem
   * Standpunkt) oder eine Tisch-Markierung gesetzt. null = normaler Modus.
   */
  readonly placing = signal<{ kind: 'link'; target: string } | { kind: 'table'; tableId: number } | null>(null);

  /** Tische des gewählten Raums aus dem Tischplan (für Phase 2: Tische im Rundgang). */
  readonly venueTables = signal<{ id: number; label: string; seats: number }[]>([]);
  readonly tableLabels = computed<Record<number, string | undefined>>(() =>
    Object.fromEntries(this.venueTables().map(t => [t.id, `${t.label} · ${t.seats} Pl.`])));

  /** Tische, die im gewählten Standpunkt noch nicht markiert sind. */
  readonly markableTables = computed(() => {
    const marked = new Set((this.selected()?.tableMarkers ?? []).map(m => m.tableId));
    return this.venueTables().filter(t => !marked.has(t.id));
  });

  /** Tische des Raums, die in KEINEM Standpunkt markiert sind (Hinweis fürs Admin-UI). */
  readonly unmarkedTableCount = computed(() => {
    const marked = new Set(this.scenes().flatMap(s => (s.tableMarkers ?? []).map(m => m.tableId)));
    return this.venueTables().filter(t => !marked.has(t.id)).length;
  });

  readonly previewOpen = signal(false);

  // ── Widget-Schalter (Entwurf) ─────────────────────────────────────────────
  /** null = unverändert gegenüber gespeicherter Einstellung */
  private readonly widgetDraft = signal<boolean | null>(null);
  readonly widgetEnabled = computed(() => this.widgetDraft() ?? !!this.widgetSvc.settings().virtualTour);
  readonly widgetLoaded  = this.widgetSvc.isLoaded;

  // ── Ungespeicherte Änderungen ─────────────────────────────────────────────
  readonly dirtySceneIds = computed(() => {
    const saved = new Map(this.savedScenes().map(s => [s.id, s]));
    return this.scenes()
      .filter(s => { const o = saved.get(s.id); return !!o && Object.keys(this.diff(o, s)).length > 0; })
      .map(s => s.id);
  });
  readonly dirty = computed(() => this.dirtySceneIds().length > 0 || this.widgetDraft() !== null);
  readonly dirtyLabel = computed(() => {
    const n = this.dirtySceneIds().length;
    const parts: string[] = [];
    if (n) parts.push(n === 1 ? '1 Standpunkt' : `${n} Standpunkte`);
    if (this.widgetDraft() !== null) parts.push('Widget-Anzeige');
    return parts.join(' · ');
  });

  /** Ziele, zu denen vom gewählten Standpunkt noch kein Pfeil führt. */
  readonly linkTargets = computed(() => {
    const sel = this.selected();
    if (!sel) return [];
    const linked = new Set(sel.links.map(l => l.target));
    return this.scenes().filter(s => s.id !== sel.id && !linked.has(s.id));
  });

  readonly placingHint = computed(() => {
    const p = this.placing();
    if (!p) return '';
    return p.kind === 'link'
      ? 'Klicke ins Bild, wo der Pfeil erscheinen soll – am besten auf den Boden in Richtung des Ziels.'
      : `Klicke im Bild auf die Tischplatte von ${this.tableLabels()[p.tableId]?.split(' · ')[0] ?? 'diesem Tisch'}.`;
  });

  ngOnInit(): void {
    this.venueSvc.load().subscribe(() => {
      const first = this.venues()[0];
      if (first) {
        this.selectVenue(first.id);
      } else {
        this.loading.set(false);
      }
    });
  }

  /** Browser-Tab schließen/neu laden mit ungespeicherten Änderungen → Rückfrage des Browsers. */
  @HostListener('window:beforeunload', ['$event'])
  onBeforeUnload(event: BeforeUnloadEvent): void {
    if (this.dirty()) event.preventDefault();
  }

  // ── Raum / Standpunkt wählen ─────────────────────────────────────────────
  selectVenue(id: string): void {
    if (this.venueId() === id) return;
    if (this.dirtySceneIds().length && !confirm('Es gibt ungespeicherte Änderungen in diesem Raum. Verwerfen und Raum wechseln?')) {
      return;
    }
    this.venueId.set(id);
    this.placing.set(null);
    this.loading.set(true);
    this.venueTables.set([]);
    this.venueSvc.loadLayout(id).subscribe({
      next: res => this.venueTables.set((res.layout?.tables ?? [])
        .map(t => ({ id: t.id, seats: t.seats, label: `Tisch ${t.displayNumber?.trim() || t.id}` }))
        .sort((a, b) => a.label.localeCompare(b.label, 'de', { numeric: true }))),
      error: () => this.venueTables.set([]),
    });
    this.tourSvc.list(id).subscribe({
      next: list => {
        this.setServerState(list, false);
        this.selectScene(list.find(s => s.isStart)?.id ?? list[0]?.id ?? null);
        this.loading.set(false);
      },
      error: err => { this.showError(err); this.loading.set(false); },
    });
  }

  selectScene(id: string | null): void {
    this.selectedId.set(id);
    this.placing.set(null);
  }

  isSceneDirty(id: string): boolean {
    return this.dirtySceneIds().includes(id);
  }

  // ── Upload (sofort gespeichert) ──────────────────────────────────────────
  onFileInput(event: Event): void {
    const input = event.target as HTMLInputElement;
    const files = Array.from(input.files ?? []);
    input.value = '';
    void this.upload(files);
  }

  onDrop(event: DragEvent): void {
    event.preventDefault();
    this.dragOver.set(false);
    void this.upload(Array.from(event.dataTransfer?.files ?? []));
  }

  /** Nacheinander statt parallel: jedes Foto braucht beim Verkleinern viel Speicher. */
  private async upload(files: File[]): Promise<void> {
    const venueId = this.venueId();
    if (!venueId || files.length === 0 || this.uploading()) return;
    this.error.set(null);

    let lastCreated: TourScene | null = null;
    for (const [i, file] of files.entries()) {
      const label = files.length > 1 ? ` (${i + 1}/${files.length})` : '';
      try {
        this.uploading.set(`Foto wird vorbereitet${label} …`);
        const prepared = await prepareTourImages(file);
        this.uploading.set(`Foto wird hochgeladen${label} …`);
        const created = await firstValueFrom(this.tourSvc.create(venueId, this.defaultName(file), prepared.image, prepared.preview));
        lastCreated = created;
        // Neuer Standpunkt ist schon gespeichert → in Server- UND Arbeitsstand aufnehmen
        this.savedScenes.update(list => [...list, created]);
        this.scenes.update(list => [...list, structuredClone(created)]);
      } catch (err) {
        this.showError(err, file.name);
        break;
      }
    }
    this.uploading.set(null);
    if (lastCreated) {
      this.selectScene(lastCreated.id);
      this.flash('Foto hochgeladen. Setze jetzt Pfeile zu den anderen Standpunkten.');
    }
  }

  private defaultName(file: File): string {
    const base = file.name.replace(/\.[^.]+$/, '').trim();
    const looksGenerated = /^(img|pxl|dsc|vid|r00|insta|pano|photo|image)?[\s_-]*\d/i.test(base) || base.length > 40;
    return looksGenerated || !base ? `Standpunkt ${this.scenes().length + 1}` : base;
  }

  // ── Bearbeiten (Entwurf) ─────────────────────────────────────────────────
  setName(name: string): void {
    const sel = this.selected();
    if (sel) this.updateLocal(sel.id, { name });
  }

  setStartView(): void {
    const sel = this.selected();
    const view = this.editor?.currentView();
    if (!sel || !view) return;
    this.updateLocal(sel.id, { initialYaw: view.yaw, initialPitch: view.pitch });
    this.flash('Startblick übernommen – zum Übernehmen „Speichern“ klicken.');
  }

  makeStart(): void {
    const sel = this.selected();
    if (!sel || sel.isStart) return;
    // Es gibt immer genau einen Einstieg: alle anderen verlieren das Flag.
    this.scenes.update(list => list.map(s => ({ ...s, isStart: s.id === sel.id })));
  }

  startPlacing(targetId: string): void {
    this.placing.set(targetId ? { kind: 'link', target: targetId } : null);
  }

  startTablePlacing(tableId: string): void {
    this.placing.set(tableId ? { kind: 'table', tableId: Number(tableId) } : null);
  }

  /** Klick ins Panorama im Platzier-Modus → Pfeil bzw. Tisch-Markierung anlegen. */
  onPlaced(pos: { yaw: number; pitch: number }): void {
    const sel = this.selected();
    const mode = this.placing();
    if (!sel || !mode) return;
    this.placing.set(null);
    if (mode.kind === 'link') {
      this.updateLocal(sel.id, { links: [...sel.links, { target: mode.target, yaw: pos.yaw, pitch: pos.pitch }] });
    } else {
      this.updateLocal(sel.id, {
        tableMarkers: [...(sel.tableMarkers ?? []), { tableId: mode.tableId, yaw: pos.yaw, pitch: pos.pitch }],
      });
    }
  }

  removeLink(targetId: string): void {
    const sel = this.selected();
    if (sel) this.updateLocal(sel.id, { links: sel.links.filter(l => l.target !== targetId) });
  }

  removeTableMarker(tableId: number): void {
    const sel = this.selected();
    if (sel) this.updateLocal(sel.id, { tableMarkers: (sel.tableMarkers ?? []).filter(m => m.tableId !== tableId) });
  }

  focusLink(targetId: string): void {
    const link = this.selected()?.links.find(l => l.target === targetId);
    if (link) this.editor?.lookAt(link.yaw, link.pitch);
  }

  focusTable(tableId: number): void {
    const m = this.selected()?.tableMarkers?.find(x => x.tableId === tableId);
    if (m) this.editor?.lookAt(m.yaw, m.pitch);
  }

  /** Pfeil in beide Richtungen: vom Ziel zurück zu diesem Standpunkt fehlt? */
  missingBackLink(targetId: string): boolean {
    const sel = this.selected();
    const target = this.scenes().find(s => s.id === targetId);
    return !!sel && !!target && !target.links.some(l => l.target === sel.id);
  }

  toggleWidget(): void {
    const next = !this.widgetEnabled();
    // Zurück auf den gespeicherten Wert → kein Entwurf mehr
    this.widgetDraft.set(next === !!this.widgetSvc.settings().virtualTour ? null : next);
  }

  // ── Sofort gespeicherte Aktionen ─────────────────────────────────────────
  move(scene: TourScene, delta: -1 | 1): void {
    const venueId = this.venueId();
    const list = [...this.scenes()];
    const i = list.findIndex(s => s.id === scene.id);
    const j = i + delta;
    if (!venueId || i < 0 || j < 0 || j >= list.length) return;
    [list[i], list[j]] = [list[j], list[i]];
    this.scenes.set(list);   // optimistisch
    this.tourSvc.reorder(venueId, list.map(s => s.id)).subscribe({
      next: res => this.setServerState(res, true),
      error: err => { this.showError(err); this.scenes.set(this.mergeDrafts(this.savedScenes())); },
    });
  }

  deleteScene(scene: TourScene): void {
    const others = this.scenes().filter(s => s.links.some(l => l.target === scene.id)).length;
    const hint = others > 0 ? `\n\n${others} Pfeil(e) anderer Standpunkte zeigen hierher und werden mit entfernt.` : '';
    if (!confirm(`Standpunkt „${scene.name}“ wirklich löschen? Das Foto wird sofort entfernt.${hint}`)) return;
    this.busy.set(true);
    this.tourSvc.delete(scene.id).subscribe({
      next: list => {
        // Entwürfe der übrigen Standpunkte behalten, Pfeile zum gelöschten entfernen
        this.scenes.update(cur => cur.map(s => ({ ...s, links: s.links.filter(l => l.target !== scene.id) })));
        this.setServerState(list, true);
        if (this.selectedId() === scene.id) this.selectScene(list.find(s => s.isStart)?.id ?? list[0]?.id ?? null);
        this.busy.set(false);
      },
      error: err => { this.showError(err); this.busy.set(false); },
    });
  }

  // ── Speichern / Verwerfen ────────────────────────────────────────────────
  async save(): Promise<void> {
    if (!this.dirty() || this.saving()) return;
    const empty = this.scenes().find(s => !s.name.trim());
    if (empty) {
      this.selectScene(empty.id);
      this.error.set('Bitte jedem Standpunkt einen Namen geben.');
      return;
    }

    this.saving.set(true);
    this.error.set(null);
    this.placing.set(null);
    try {
      const saved = new Map(this.savedScenes().map(s => [s.id, s]));
      // Den neuen Einstieg zuletzt speichern: der Server nimmt dabei allen anderen
      // das Flag — so kann ein früherer Patch es nicht wieder überschreiben.
      const ids = [...this.dirtySceneIds()].sort((a, b) =>
        Number(this.byId(a)?.isStart ?? false) - Number(this.byId(b)?.isStart ?? false));
      for (const id of ids) {
        const cur = this.byId(id);
        const old = saved.get(id);
        if (!cur || !old) continue;
        const patch = this.diff(old, cur);
        // isStart:false wird nicht gesendet — Abwählen geht nur über einen anderen Einstieg.
        if (patch.isStart === false) delete patch.isStart;
        if (Object.keys(patch).length === 0) continue;
        const list = await firstValueFrom(this.tourSvc.update(id, patch));
        this.setServerState(list, true);
      }

      const widget = this.widgetDraft();
      if (widget !== null) {
        await firstValueFrom(this.widgetSvc.save({ virtualTour: widget }));
        this.widgetDraft.set(null);
      }

      this.saved.set(true);
      setTimeout(() => this.saved.set(false), 2500);
    } catch (err) {
      // Bereits gespeicherte Standpunkte sind übernommen (setServerState), der Rest bleibt Entwurf.
      this.showError(err);
    } finally {
      this.saving.set(false);
    }
  }

  discard(): void {
    this.scenes.set(this.savedScenes().map(s => structuredClone(s)));
    this.widgetDraft.set(null);
    this.placing.set(null);
    this.error.set(null);
  }

  // ── Hilfen ───────────────────────────────────────────────────────────────
  private byId(id: string): TourScene | undefined {
    return this.scenes().find(s => s.id === id);
  }

  private updateLocal(id: string, patch: TourSceneUpdate): void {
    this.scenes.update(list => list.map(s => s.id === id ? { ...s, ...patch } : s));
  }

  /**
   * Neuer Serverstand. keepDrafts = true: noch nicht gespeicherte Änderungen der
   * Arbeitskopie bleiben erhalten (z. B. nach Löschen/Sortieren eines anderen Standpunkts).
   */
  private setServerState(list: TourScene[], keepDrafts: boolean): void {
    const sorted = [...list].sort((a, b) => a.position - b.position);
    const merged = keepDrafts ? this.mergeDrafts(sorted) : sorted.map(s => structuredClone(s));
    this.savedScenes.set(sorted);
    this.scenes.set(merged);
  }

  /** Serverstand + lokale Entwürfe (nur editierbare Felder) */
  private mergeDrafts(server: TourScene[]): TourScene[] {
    const savedBefore = new Map(this.savedScenes().map(s => [s.id, s]));
    const local = new Map(this.scenes().map(s => [s.id, s]));
    return server.map(srv => {
      const cur = local.get(srv.id);
      const old = savedBefore.get(srv.id);
      if (!cur || !old) return structuredClone(srv);
      // Nur Felder übernehmen, die lokal tatsächlich geändert wurden
      return { ...structuredClone(srv), ...this.diff(old, cur), position: srv.position };
    });
  }

  /** Geänderte, editierbare Felder (Werte aus b) */
  private diff(a: TourScene, b: TourScene): TourSceneUpdate {
    const out: Record<string, unknown> = {};
    for (const key of EDITABLE) {
      if (JSON.stringify(a[key] ?? null) !== JSON.stringify(b[key] ?? null)) out[key] = b[key];
    }
    return out as TourSceneUpdate;
  }

  private showError(err: unknown, fileName?: string): void {
    let msg = 'Das hat leider nicht geklappt.';
    if (err instanceof HttpErrorResponse) {
      msg = err.error?.error ?? (err.status === 413 ? 'Das Foto ist zu groß.' : msg);
    } else if (err instanceof Error) {
      msg = err.message;
    }
    this.error.set(fileName ? `${fileName}: ${msg}` : msg);
  }

  private flash(text: string): void {
    this.notice.set(text);
    setTimeout(() => { if (this.notice() === text) this.notice.set(null); }, 4000);
  }
}
