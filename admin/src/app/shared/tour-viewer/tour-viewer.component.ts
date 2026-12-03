import {
  AfterViewInit, Component, ElementRef, EventEmitter, Input, NgZone, OnDestroy, Output, ViewChild, ViewEncapsulation,
  computed, inject, signal,
} from '@angular/core';
import type { Viewer } from '@photo-sphere-viewer/core';
import type { MarkerConfig, MarkersPlugin } from '@photo-sphere-viewer/markers-plugin';
import type { VirtualTourNode, VirtualTourPlugin } from '@photo-sphere-viewer/virtual-tour-plugin';

const TEXTS = {
  de: {
    loading: 'Rundgang wird geladen …',
    failed: 'Der Rundgang kann auf diesem Gerät leider nicht angezeigt werden.',
    scenes: 'Standpunkte',
    seats: 'Pl.',
    tableFree: 'Antippen zum Wählen',
    tableBusy: 'Belegt',
    tableUnsuitable: 'Nicht passend',
    tableSelected: 'Ausgewählt ✓',
    psv: {
      zoom: 'Zoom', zoomOut: 'Verkleinern', zoomIn: 'Vergrößern',
      moveUp: 'Nach oben', moveDown: 'Nach unten', moveLeft: 'Nach links', moveRight: 'Nach rechts',
      fullscreen: 'Vollbild', close: 'Schließen',
      twoFingers: 'Zum Bewegen zwei Finger verwenden',
      ctrlZoom: 'Strg + Mausrad zum Zoomen',
      loadError: 'Das Panorama konnte nicht geladen werden.',
      webglError: 'Dein Browser unterstützt WebGL nicht.',
      menu: 'Menü', download: 'Download',
    },
  },
  en: {
    loading: 'Loading tour …',
    failed: 'Unfortunately the tour cannot be displayed on this device.',
    scenes: 'Viewpoints',
    seats: 'seats',
    tableFree: 'Tap to select',
    tableBusy: 'Taken',
    tableUnsuitable: 'Not suitable',
    tableSelected: 'Selected ✓',
    psv: {
      zoom: 'Zoom', zoomOut: 'Zoom out', zoomIn: 'Zoom in',
      moveUp: 'Move up', moveDown: 'Move down', moveLeft: 'Move left', moveRight: 'Move right',
      fullscreen: 'Fullscreen', close: 'Close',
      twoFingers: 'Use two fingers to move',
      ctrlZoom: 'Use ctrl + scroll to zoom',
      loadError: 'The panorama could not be loaded.',
      webglError: 'Your browser does not support WebGL.',
      menu: 'Menu', download: 'Download',
    },
  },
} as const;

/**
 * Tisch-Auswahl im Rundgang (Phase 2). Der Zustand je Tisch kommt vom Aufrufer —
 * im Widget aus denselben Daten wie der 2D-Tischplan (Verfügbarkeit + engste Passung).
 */
export interface TourTablePick {
  /** Zustand je technischer Tisch-ID. Fehlt eine ID, wird die Markierung nicht gezeigt. */
  tables: Record<number, { state: 'free' | 'busy' | 'unsuitable'; label: string; seats: number }>;
  selectedId: number | null;
}

/** Ein Standpunkt, wie ihn Admin-API und Widget-API liefern. */
export interface TourViewerScene {
  id: string;
  name: string;
  imageUrl: string;
  previewUrl: string;
  isStart: boolean;
  initialYaw: number;
  initialPitch: number;
  links: { target: string; yaw: number; pitch: number }[];
  /** Phase 2: Tische im Panorama (technische Tisch-ID aus dem Tischplan). */
  tableMarkers?: { tableId: number; yaw: number; pitch: number }[];
}

/**
 * 360°-Rundgang (Street-View-Prinzip) auf Basis von Photo Sphere Viewer.
 *
 * Die Bibliothek (inkl. three.js, zusammen mehrere hundert KB) wird erst per
 * dynamischem import() geladen, wenn diese Komponente erscheint — sie landet in
 * einem eigenen Chunk und belastet den normalen Seitenaufbau nicht.
 *
 * ViewEncapsulation.None: Der Viewer erzeugt sein DOM selbst (ohne Angulars
 * _ngcontent-Attribute), die Bibliotheks-Styles müssen also global greifen.
 * Eigene Klassen sind deshalb konsequent mit "tv-" präfixiert.
 *
 * Diese Datei existiert identisch in admin/ und widget/ (getrennte Apps).
 */
@Component({
  selector: 'app-tour-viewer',
  standalone: true,
  encapsulation: ViewEncapsulation.None,
  templateUrl: './tour-viewer.component.html',
  styleUrl: './tour-viewer.component.scss',
})
export class TourViewerComponent implements AfterViewInit, OnDestroy {
  private readonly zone = inject(NgZone);

  @Input({ required: true }) set scenes(value: TourViewerScene[]) { this._scenes.set(value ?? []); }
  /** Optional: in diesem Standpunkt starten (sonst Start-Standpunkt). */
  @Input() startSceneId: string | null = null;
  /** Oberflächensprache (Widget kann Englisch sein). */
  @Input() lang: 'de' | 'en' = 'de';
  /** Phase 2: Tische im Panorama als wählbare Markierungen zeigen (null = reiner Rundgang). */
  @Input() tablePick: TourTablePick | null = null;
  /** Gast hat einen freien, passenden Tisch angeklickt. */
  @Output() readonly tablePicked = new EventEmitter<number>();

  get txt() { return TEXTS[this.lang] ?? TEXTS.de; }

  @ViewChild('host', { static: true }) private host!: ElementRef<HTMLDivElement>;

  private readonly _scenes = signal<TourViewerScene[]>([]);
  readonly sceneList = computed(() => this._scenes());
  readonly currentId = signal<string | null>(null);
  readonly loading   = signal(true);
  readonly failed    = signal(false);

  private viewer?: Viewer;
  private tour?: VirtualTourPlugin;
  private destroyed = false;

  async ngAfterViewInit(): Promise<void> {
    const scenes = this._scenes();
    if (scenes.length === 0) {
      this.loading.set(false);
      return;
    }

    try {
      const [{ Viewer }, { MarkersPlugin }, { VirtualTourPlugin }] = await Promise.all([
        import('@photo-sphere-viewer/core'),
        import('@photo-sphere-viewer/markers-plugin'),
        import('@photo-sphere-viewer/virtual-tour-plugin'),
      ]);
      if (this.destroyed) return;

      const start = scenes.find(s => s.id === this.startSceneId)
        ?? scenes.find(s => s.isStart)
        ?? scenes[0];
      const ids   = new Set(scenes.map(s => s.id));

      const nodes: VirtualTourNode[] = scenes.map(s => ({
        id: s.id,
        panorama: s.imageUrl,
        thumbnail: s.previewUrl,
        name: s.name,
        caption: s.name,
        // Pfeile auf gelöschte Standpunkte (veralteter Cache) still ignorieren
        links: s.links
          .filter(l => ids.has(l.target))
          .map(l => ({ nodeId: l.target, position: { yaw: l.yaw, pitch: l.pitch } })),
        // Tisch-Markierungen gehören zum Standpunkt — das Plugin tauscht sie beim
        // Standpunkt-Wechsel automatisch mit aus.
        markers: this.tableMarkersFor(s),
      }));

      // Außerhalb der Angular-Zone: der Viewer rendert per requestAnimationFrame
      // in Dauerschleife — sonst löst jedes Frame eine Change Detection aus.
      this.zone.runOutsideAngular(() => {
        this.viewer = new Viewer({
          container: this.host.nativeElement,
          defaultYaw: start.initialYaw,
          defaultPitch: start.initialPitch,
          defaultZoomLvl: 0,
          touchmoveTwoFingers: false,
          mousewheelCtrlKey: false,
          navbar: ['zoom', 'caption', 'fullscreen'],
          loadingTxt: this.txt.loading,
          lang: this.txt.psv as never,
          plugins: [
            MarkersPlugin,
            VirtualTourPlugin.withConfig({
              positionMode: 'manual',
              renderMode: '3d',
              nodes,
              startNodeId: start.id,
              preload: true,
              showLinkTooltip: true,
              transitionOptions: { showLoader: true, speed: '20rpm', effect: 'fade', rotation: true },
            }),
          ],
        });

        this.tour = this.viewer.getPlugin(VirtualTourPlugin) as VirtualTourPlugin;
        const markers = this.viewer.getPlugin(MarkersPlugin) as MarkersPlugin;
        markers.addEventListener('select-marker', ({ marker }) => {
          if (!marker.id.startsWith('table-')) return;
          const tableId = Number(marker.id.slice(6));
          if (this.tablePick?.tables[tableId]?.state === 'free') {
            this.zone.run(() => this.tablePicked.emit(tableId));
          }
        });
        this.tour.addEventListener('node-changed', ({ node }) => {
          this.zone.run(() => { this.currentId.set(node.id); this.loading.set(false); });
        });
        this.viewer.addEventListener('panorama-error', () => {
          this.zone.run(() => { this.failed.set(true); this.loading.set(false); });
        });
      });
    } catch {
      // Kein WebGL, Chunk-Ladefehler o. Ä.
      this.failed.set(true);
      this.loading.set(false);
    }
  }

  private tableMarkersFor(scene: TourViewerScene): MarkerConfig[] {
    const pick = this.tablePick;
    if (!pick) return [];
    return (scene.tableMarkers ?? []).flatMap(m => {
      const t = pick.tables[m.tableId];
      if (!t) return [];
      const selected = pick.selectedId === m.tableId;
      const status = selected ? this.txt.tableSelected
        : t.state === 'free' ? this.txt.tableFree
        : t.state === 'busy' ? this.txt.tableBusy
        : this.txt.tableUnsuitable;
      return [{
        id: `table-${m.tableId}`,
        position: { yaw: m.yaw, pitch: m.pitch },
        anchor: 'bottom center',
        html: `<div class="tv-table tv-table--${selected ? 'selected' : t.state}">`
          + `<span class="tv-table__label">${escapeHtml(t.label)} · ${t.seats} ${escapeHtml(this.txt.seats)}</span>`
          + `<span class="tv-table__status">${escapeHtml(status)}</span></div>`,
      }];
    });
  }

  /** Thumbnail-Leiste: direkt zu einem Standpunkt springen, mit dessen Startblick. */
  goTo(scene: TourViewerScene): void {
    if (!this.tour || scene.id === this.currentId()) return;
    this.zone.runOutsideAngular(() => {
      this.tour!.setCurrentNode(scene.id, { rotateTo: { yaw: scene.initialYaw, pitch: scene.initialPitch } });
    });
  }

  ngOnDestroy(): void {
    this.destroyed = true;
    this.viewer?.destroy();
  }
}

function escapeHtml(value: string): string {
  return value.replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]!));
}
