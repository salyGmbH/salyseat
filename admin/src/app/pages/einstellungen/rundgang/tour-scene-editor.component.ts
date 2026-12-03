import {
  AfterViewInit, Component, ElementRef, EventEmitter, Input, NgZone, OnChanges, OnDestroy, Output,
  SimpleChanges, ViewChild, ViewEncapsulation, inject, signal,
} from '@angular/core';
import type { Viewer } from '@photo-sphere-viewer/core';
import type { MarkersPlugin } from '@photo-sphere-viewer/markers-plugin';
import { TourScene } from '../../../services/tour.service';

/**
 * Bearbeitungs-Ansicht EINES Standpunkts: zeigt das Panorama mit den gesetzten
 * Pfeilen als Marker. Im Platzier-Modus liefert ein Klick ins Bild die
 * Blickrichtung (yaw/pitch) für einen neuen Pfeil.
 *
 * Bewusst ohne VirtualTourPlugin — hier soll man nicht wegnavigieren, sondern
 * den aktuellen Standpunkt bearbeiten. Die Gäste-Ansicht ist TourViewerComponent.
 */
@Component({
  selector: 'app-tour-scene-editor',
  standalone: true,
  encapsulation: ViewEncapsulation.None,
  template: `
    <div class="tse" [class.is-placing]="placing">
      <div #host class="tse__host"></div>
      @if (placing) {
        <div class="tse__hint">{{ placingHint }}</div>
      }
      @if (failed()) {
        <div class="tse__error">Das Panorama konnte nicht geladen werden.</div>
      }
    </div>
  `,
  styleUrl: './tour-scene-editor.component.scss',
})
export class TourSceneEditorComponent implements AfterViewInit, OnChanges, OnDestroy {
  private readonly zone = inject(NgZone);

  @Input({ required: true }) scene!: TourScene;
  /** Namen aller Standpunkte (für die Beschriftung der Pfeile). */
  @Input() sceneNames: Record<string, string> = {};
  /** Anzeige-Bezeichnung je Tisch-ID ("Tisch 4 · 4 Pl."); fehlt ein Eintrag, existiert der Tisch nicht mehr. */
  @Input() tableLabels: Record<number, string | undefined> = {};
  @Input() placing = false;
  /** Text der Anleitung im Platzier-Modus. */
  @Input() placingHint = '';

  @Output() readonly placed = new EventEmitter<{ yaw: number; pitch: number }>();
  @Output() readonly linkClicked = new EventEmitter<string>();
  @Output() readonly tableClicked = new EventEmitter<number>();

  @ViewChild('host', { static: true }) private host!: ElementRef<HTMLDivElement>;

  readonly failed = signal(false);

  private viewer?: Viewer;
  private markers?: MarkersPlugin;
  private loadedSceneId: string | null = null;
  private destroyed = false;

  async ngAfterViewInit(): Promise<void> {
    try {
      const [{ Viewer }, { MarkersPlugin }] = await Promise.all([
        import('@photo-sphere-viewer/core'),
        import('@photo-sphere-viewer/markers-plugin'),
      ]);
      if (this.destroyed) return;

      this.zone.runOutsideAngular(() => {
        this.viewer = new Viewer({
          container: this.host.nativeElement,
          panorama: this.scene.imageUrl,
          defaultYaw: this.scene.initialYaw,
          defaultPitch: this.scene.initialPitch,
          defaultZoomLvl: 0,
          mousewheelCtrlKey: false,
          navbar: ['zoom', 'fullscreen'],
          loadingTxt: 'Wird geladen …',
          plugins: [MarkersPlugin],
        });
        this.loadedSceneId = this.scene.id;
        this.markers = this.viewer.getPlugin(MarkersPlugin) as MarkersPlugin;

        this.viewer.addEventListener('ready', () => this.renderMarkers(), { once: true });
        this.viewer.addEventListener('panorama-error', () => this.zone.run(() => this.failed.set(true)));
        this.viewer.addEventListener('click', ({ data }) => {
          if (!this.placing || data.rightclick) return;
          this.zone.run(() => this.placed.emit({ yaw: data.yaw, pitch: data.pitch }));
        });
        this.markers.addEventListener('select-marker', ({ marker }) => {
          this.zone.run(() => {
            if (marker.id.startsWith('table-')) {
              this.tableClicked.emit(Number(marker.id.slice(6)));
            } else {
              this.linkClicked.emit(marker.id.replace(/^link-/, ''));
            }
          });
        });
      });
    } catch {
      this.failed.set(true);
    }
  }

  ngOnChanges(changes: SimpleChanges): void {
    if (!this.viewer || !(changes['scene'] || changes['tableLabels'] || changes['sceneNames'])) return;

    if (changes['scene'] && this.scene.id !== this.loadedSceneId) {
      // Anderer Standpunkt → Panorama tauschen, mit dessen Startblick
      this.loadedSceneId = this.scene.id;
      this.failed.set(false);
      this.markers?.clearMarkers();
      this.zone.runOutsideAngular(() => {
        this.viewer!.setPanorama(this.scene.imageUrl, {
          position: { yaw: this.scene.initialYaw, pitch: this.scene.initialPitch },
          zoom: 0,
          transition: false,
        }).then(() => this.renderMarkers());
      });
    } else {
      this.renderMarkers();
    }
  }

  /** Aktuelle Blickrichtung — für "Als Startblick festlegen". */
  currentView(): { yaw: number; pitch: number } | null {
    if (!this.viewer) return null;
    const p = this.viewer.getPosition();
    return { yaw: p.yaw, pitch: p.pitch };
  }

  /** Blick zu einem Pfeil drehen (Klick in der Pfeil-Liste). */
  lookAt(yaw: number, pitch: number): void {
    this.zone.runOutsideAngular(() => this.viewer?.animate({ yaw, pitch, speed: '8rpm' }));
  }

  private renderMarkers(): void {
    if (!this.markers) return;
    this.zone.runOutsideAngular(() => {
      const links = this.scene.links.map(l => ({
        id: `link-${l.target}`,
        position: { yaw: l.yaw, pitch: l.pitch },
        html: `<div class="tse-marker"><span class="tse-marker__arrow">➜</span><span class="tse-marker__label">${escapeHtml(this.sceneNames[l.target] ?? 'Standpunkt')}</span></div>`,
        anchor: 'center center',
      }));
      const tables = (this.scene.tableMarkers ?? []).map(m => {
        const label = this.tableLabels[m.tableId];
        return {
          id: `table-${m.tableId}`,
          position: { yaw: m.yaw, pitch: m.pitch },
          html: `<div class="tse-table${label ? '' : ' is-orphan'}">${escapeHtml(label ?? `Tisch #${m.tableId} – existiert nicht mehr`)}</div>`,
          anchor: 'bottom center',
        };
      });
      this.markers!.setMarkers([...links, ...tables]);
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
