import { Component, ElementRef, HostListener, OnInit, computed, inject, signal, ViewChild, Signal } from '@angular/core';
import { MatIconModule } from '@angular/material/icon';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { DatePipe, DecimalPipe } from '@angular/common';
import { toSignal } from '@angular/core/rxjs-interop';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { RoomsService } from '../../services/rooms.service';
import { RoomBlocksService, VenueBlock, AffectedReservation } from '../../services/room-blocks.service';
import { TableBlockService, TableBlock } from '../../services/table-block.service';
import { PlacedTable, PlacedWall, PlacedDecor, SavedRoom, TableType, DecorType, getLabelWidth } from '../../services/room.types';
import { OpenDatePickerDirective } from '../../shared/directives/open-date-picker.directive';
import { localDateIso } from '../../shared/local-date.util';

interface MergeDialogData {
  movingId: number;
  targetId: number;
  originalSeatsA: number;
  originalSeatsB: number;
}

type ActiveDrag =
  | { mode: 'move-table'; id: number; offsetX: number; offsetY: number }
  | { mode: 'rotate';     id: number; kind: 'table' | 'wall' | 'decor'; cx: number; cy: number; startAngle: number; startRotation: number }
  | { mode: 'resize';     id: number; kind: 'table' | 'decor'; cx: number; cy: number; startScale: number; startDist: number }
  | { mode: 'move-wall';  id: number; offsetX: number; offsetY: number }
  | { mode: 'wall-len';   id: number; fixedX: number; fixedY: number; axisX: number; axisY: number }
  | { mode: 'move-decor'; id: number; offsetX: number; offsetY: number };

@Component({
  selector: 'app-restaurant-plan',
  standalone: true,
  imports: [MatIconModule, RouterLink, DatePipe, DecimalPipe, TranslateModule, OpenDatePickerDirective],
  templateUrl: './restaurant-plan.component.html',
  styleUrl: './restaurant-plan.component.scss'
})
export class RestaurantPlanComponent implements OnInit {
  @ViewChild('canvas') canvasRef!: ElementRef<HTMLDivElement>;

  // ── Pan & Zoom ────────────────────────────────────────────────────────────
  panX  = signal(0);
  panY  = signal(0);
  zoom  = signal(1);

  readonly ZOOM_MIN = 0.25;
  readonly ZOOM_MAX = 3;
  readonly ZOOM_STEP = 0.15;

  canvasTransform = computed(() =>
    `translate(${this.panX()}px, ${this.panY()}px) scale(${this.zoom()})`
  );

  zoomIn()  { this.zoom.update(z => Math.min(this.ZOOM_MAX, +(z + this.ZOOM_STEP).toFixed(2))); }
  zoomOut() { this.zoom.update(z => Math.max(this.ZOOM_MIN, +(z - this.ZOOM_STEP).toFixed(2))); }
  zoomReset() { this.zoom.set(1); this.panX.set(0); this.panY.set(0); }

  // ── Ansichts-Einstellungen (wie Raumübersicht → Einstellungen) ───────────
  // Bewusst dieselben localStorage-Schlüssel wie in raum-detail: es ist eine
  // persönliche Vorliebe („ich will den Plan nicht versehentlich verschieben“),
  // die für beide Pläne gelten soll, statt sie an zwei Stellen zu pflegen.
  // Default wie dort: aktiv, nur ein explizites 'false' schaltet ab.
  private readonly PLAN_PAN_KEY  = 'salyseat_plan_pan_enabled';
  private readonly PLAN_ZOOM_KEY = 'salyseat_plan_zoom_enabled';

  planPanEnabled  = signal<boolean>(localStorage.getItem(this.PLAN_PAN_KEY)  !== 'false');
  planZoomEnabled = signal<boolean>(localStorage.getItem(this.PLAN_ZOOM_KEY) !== 'false');
  viewSettingsOpen = signal(false);

  togglePlanPan(enabled: boolean): void {
    this.planPanEnabled.set(enabled);
    try { localStorage.setItem(this.PLAN_PAN_KEY, String(enabled)); } catch { /* ignore */ }
    if (!enabled && !this.planZoomEnabled()) this.zoomReset();
  }

  togglePlanZoom(enabled: boolean): void {
    this.planZoomEnabled.set(enabled);
    try { localStorage.setItem(this.PLAN_ZOOM_KEY, String(enabled)); } catch { /* ignore */ }
    if (!enabled && !this.planPanEnabled()) this.zoomReset();
  }

  /** Konvertiert Client-Koordinaten in Welt-Koordinaten (berücksichtigt Pan & Zoom). */
  private clientToWorld(clientX: number, clientY: number): { x: number; y: number } {
    const rect = this.canvasRef.nativeElement.getBoundingClientRect();
    return {
      x: (clientX - rect.left  - this.panX()) / this.zoom(),
      y: (clientY - rect.top   - this.panY()) / this.zoom(),
    };
  }

  // Auto-Pan während Drag
  private autoPanRAF: number | null = null;
  private autoPanVX = 0;
  private autoPanVY = 0;

  private startAutoPan() {
    if (this.autoPanRAF !== null) return;
    const step = () => {
      if (this.autoPanVX === 0 && this.autoPanVY === 0) {
        this.autoPanRAF = null;
        return;
      }
      this.panX.update(p => p + this.autoPanVX);
      this.panY.update(p => p + this.autoPanVY);
      this.autoPanRAF = requestAnimationFrame(step);
    };
    this.autoPanRAF = requestAnimationFrame(step);
  }

  private stopAutoPan() {
    if (this.autoPanRAF !== null) { cancelAnimationFrame(this.autoPanRAF); this.autoPanRAF = null; }
    this.autoPanVX = 0;
    this.autoPanVY = 0;
  }

  isEditing       = signal(false);
  placedTables    = signal<PlacedTable[]>([]);
  placedWalls     = signal<PlacedWall[]>([]);
  placedDecors    = signal<PlacedDecor[]>([]);
  selectedTableId = signal<number | null>(null);
  selectedWallId  = signal<number | null>(null);
  selectedDecorId = signal<number | null>(null);
  editingSeatsId  = signal<number | null>(null);
  /** Tisch, dessen frei definierbare Tischnummer gerade bearbeitet wird. */
  editingNumberId = signal<number | null>(null);

  /**
   * Kombinieren-Modus: solange gesetzt, wartet der Editor auf den Klick auf
   * einen zweiten Tisch, um beide bidirektional als `combinableWith`
   * miteinander zu verknüpfen (siehe onTableMouseDown). Anders als
   * `mergedWith` bleiben beide Tische dabei eigenständig — die Verknüpfung
   * sagt dem Backend nur, dass beide bei zu großen Reservierungen
   * automatisch zusammen zugewiesen werden dürfen.
   */
  combineLinkSourceId = signal<number | null>(null);

  /** Öffnet/schließt die Übersicht "Welche Tische sind kombiniert?" im Header. */
  combineOverviewOpen = signal(false);

  /** Öffnet/schließt den fixierten Hilfe-Dialog, der die Editor-Funktionen
   *  (Zusammenstellen vs. Kombinieren, Sperren, Palette, ...) erklärt. */
  helpOpen = signal(false);

  // Edit-Modus: id des geladenen Raums, sonst null = neuer Raum
  editingRoomId  = signal<string | null>(null);
  currentRoomName = signal<string>('');
  saveFeedback    = signal<string | null>(null);

  // Dialoge
  mergeConfirmDialog = signal<MergeDialogData | null>(null);
  mergeSeatsDialog   = signal<MergeDialogData | null>(null);
  splitDialog        = signal<number | null>(null); // id eines der beiden Tische
  saveDialogOpen     = signal(false);
  saveError          = signal<string | null>(null);
  discardDialogOpen  = signal(false);
  deleteConfirmOpen  = signal(false);
  deleteError        = signal<string | null>(null);
  deleteBlockedCount = signal<number | null>(null); // > null = 409, zeigt Force-Option

  /** Sicherheitsabfrage vor dem Aufheben einer Raum-/Tischsperrung, damit ein
   *  versehentlicher Klick auf den Papierkorb nicht sofort die Sperrung löscht. */
  unblockConfirm = signal<{ scope: 'room' | 'table'; id: string } | null>(null);
  mergeSeatsInput    = 8;
  roomNameInput      = '';

  // Raum sperren — Modal & Formular
  blockModalOpen = signal(false);
  venueBlocks    = signal<VenueBlock[]>([]);
  tableBlocksForRoom = signal<TableBlock[]>([]);
  blockError     = signal<string | null>(null);
  blockSaving    = signal(false);

  /** 'room' = ganzer Raum gesperrt, 'table' = nur ein einzelner Tisch. */
  blockScope    : 'room' | 'table' = 'room';
  blockTableId  : number | null = null;
  blockDateFrom = '';
  blockDateTo   = '';
  blockFullDay  = true;
  blockTimeFrom = '';
  blockTimeTo   = '';
  blockReason   = '';

  /** Von der zuletzt angelegten Sperre betroffene, bestehende Reservierungen (Hinweis, keine Auto-Stornierung). */
  blockAffectedReservations = signal<AffectedReservation[]>([]);

  private nextId     = 1;
  private activeDrag: ActiveDrag | null = null;
  private dragFromPalette: TableType | 'wall' | DecorType | null = null;

  /** Liste aller verfügbaren Dekor-Typen (Palette-Reihenfolge). */
  readonly decorPaletteSquare: DecorType[]  = ['plant', 'pillar', 'door', 'wc', 'stairs', 'entrance', 'coatrack', 'cashier'];
  readonly decorPaletteWide:   DecorType[]  = ['bar', 'stage', 'sofa'];
  readonly decorPaletteWindow: DecorType[]  = ['window'];

  /** Lesbare Beschriftung pro Dekor-Typ. */
  readonly decorLabels: Record<DecorType, string> = {
    plant:    'restaurant_plan.plant',
    pillar:   'restaurant_plan.pillar',
    door:     'restaurant_plan.door',
    window:   'restaurant_plan.window',
    stairs:   'restaurant_plan.stairs',
    wc:       'restaurant_plan.wc',
    entrance: 'restaurant_plan.entrance',
    bar:      'restaurant_plan.bar',
    stage:    'restaurant_plan.stage',
    coatrack: 'restaurant_plan.coatrack',
    sofa:     'restaurant_plan.sofa',
    cashier:  'restaurant_plan.cashier',
    label:    'restaurant_plan.label',
  };

  editingLabelId = signal<number | null>(null);

  private readonly roomsService   = inject(RoomsService);
  private readonly roomBlocksSvc  = inject(RoomBlocksService);
  private readonly tableBlockSvc  = inject(TableBlockService);
  private readonly router        = inject(Router);
  private readonly route         = inject(ActivatedRoute);
  private readonly translate     = inject(TranslateService);

  private readonly paramMap = toSignal(this.route.paramMap);

  // Liste der gespeicherten Räume (für die Landing Page)
  savedRooms = this.roomsService.rooms;

  readonly currentRoomIsBlocked = computed(() => {
    const id = this.editingRoomId();
    if (!id) return false;
    return this.savedRooms().find(r => r.id === id)?.isBlockedToday ?? false;
  });

  /** Gesamtzahl aktiver Sperrzeiten (Raum + einzelne Tische) für den Badge
   *  am "Raum / Tisch sperren"-Button. */
  readonly totalActiveBlocks = computed(() => this.venueBlocks().length + this.tableBlocksForRoom().length);

  readonly saving = signal(false);

  ngOnInit(): void {
    this.roomsService.load().subscribe(() => {
      const id = this.paramMap()?.get('id');
      if (id) {
        this.roomsService.loadRoomLayout(id).subscribe(() => this.loadRoomForEditing(id));
      }
    });
  }

  // ── Edit-Modus ─────────────────────────────────────────────────────────
  editRoom(id: string) {
    this.router.navigate(['/restaurant-plan', id]);
  }

  private loadRoomForEditing(id: string) {
    const room = this.roomsService.getRoom(id);
    if (!room) {
      this.router.navigate(['/restaurant-plan']);
      return;
    }
    // deep-copy, damit Änderungen erst beim Speichern greifen
    const tables = JSON.parse(JSON.stringify(room.tables)) as PlacedTable[];
    const walls  = JSON.parse(JSON.stringify(room.walls))  as PlacedWall[];
    const decors = JSON.parse(JSON.stringify(room.decors ?? [])) as PlacedDecor[];
    this.placedTables.set(tables);
    this.placedWalls.set(walls);
    this.placedDecors.set(decors);
    this.editingRoomId.set(room.id);
    this.currentRoomName.set(room.name);
    this.isEditing.set(true);

    // nextId so setzen, dass neue Elemente keine Kollisionen haben
    const maxId = Math.max(
      0,
      ...tables.map(t => t.id),
      ...walls.map(w => w.id),
      ...decors.map(d => d.id),
    );
    this.nextId = maxId + 1;

    // Sperrzeiten direkt mitladen, damit der Badge am "Raum / Tisch
    // sperren"-Button auch ohne geöffneten Dialog die korrekte Anzahl zeigt.
    this.loadBlocksForRoom(room.id);
  }

  /** Lädt Raum- und Tisch-Sperrzeiten für die angegebene Raum-ID neu. */
  private loadBlocksForRoom(id: string) {
    this.roomBlocksSvc.getBlocks(id).subscribe({
      next: blocks => this.venueBlocks.set(blocks),
      error: () => this.venueBlocks.set([]),
    });
    this.tableBlockSvc.loadForVenue(id).subscribe({
      next: () => this.tableBlocksForRoom.set(this.tableBlockSvc.blocksForRoom(id)),
      error: () => this.tableBlocksForRoom.set([]),
    });
  }

  // ── Editor ───────────────────────────────────────────────────────────────

  openEditor() {
    this.resetEditor();
    this.isEditing.set(true);
  }

  closeEditor() {
    // Beim Verlassen Editor zurücksetzen und ggf. Route bereinigen
    this.isEditing.set(false);
    this.resetEditor();
    if (this.paramMap()?.get('id')) {
      this.router.navigate(['/restaurant-plan']);
    }
  }

  private resetEditor() {
    this.placedTables.set([]);
    this.placedWalls.set([]);
    this.placedDecors.set([]);
    this.selectedTableId.set(null);
    this.selectedWallId.set(null);
    this.selectedDecorId.set(null);
    this.editingSeatsId.set(null);
    this.editingLabelId.set(null);
    this.editingRoomId.set(null);
    this.currentRoomName.set('');
    this.saveFeedback.set(null);
    this.saveError.set(null);
    this.nextId = 1;
    this.panX.set(0);
    this.panY.set(0);
    this.zoom.set(1);
  }

  /** True, wenn überhaupt etwas im Plan liegt (Tisch, Wand oder Dekor). */
  private hasAnyContent(): boolean {
    return this.placedTables().length > 0
        || this.placedWalls().length > 0
        || this.placedDecors().length > 0;
  }

  // ── Speichern ────────────────────────────────────────────────────────────

  openSaveDialog() {
    if (!this.hasAnyContent()) {
      this.saveError.set(this.translate.instant('restaurant_plan.save_error_empty'));
      this.saveDialogOpen.set(true);
      return;
    }
    this.saveError.set(null);
    // im Edit-Modus den bestehenden Namen vorausfüllen, sonst leer
    this.roomNameInput = this.editingRoomId() ? this.currentRoomName() : '';
    this.saveDialogOpen.set(true);
    setTimeout(() => {
      const input = document.querySelector('.dialog__name-input') as HTMLInputElement | null;
      input?.focus();
      input?.select();
    }, 0);
  }

  cancelSaveDialog() {
    this.saveDialogOpen.set(false);
    this.saveError.set(null);
  }

  confirmSaveRoom() {
    const name = this.roomNameInput.trim();
    if (!name) {
      this.saveError.set(this.translate.instant('restaurant_plan.save_error_name'));
      return;
    }
    if (!this.hasAnyContent()) {
      this.saveError.set(this.translate.instant('restaurant_plan.save_error_content'));
      return;
    }

    const existingId = this.editingRoomId();
    this.saving.set(true);

    if (existingId) {
      this.roomsService.updateRoom(existingId, {
        name,
        tables: this.placedTables(),
        walls:  this.placedWalls(),
        decors: this.placedDecors(),
      }).subscribe({
        next: () => {
          this.saving.set(false);
          this.currentRoomName.set(name);
          this.saveDialogOpen.set(false);
          this.saveError.set(null);
          this.showSaveFeedback(`"${name}" ${this.translate.instant('restaurant_plan.updated')}`);
        },
        error: () => {
          this.saving.set(false);
          this.saveError.set(this.translate.instant('restaurant_plan.save_generic_error'));
        },
      });
    } else {
      this.roomsService.addRoom(name, this.placedTables(), this.placedWalls(), this.placedDecors()).subscribe({
        next: (room) => {
          this.saving.set(false);
          this.saveDialogOpen.set(false);
          this.saveError.set(null);
          this.router.navigate(['/restaurant-plan', room.id]);
        },
        error: () => {
          this.saving.set(false);
          this.saveError.set(this.translate.instant('restaurant_plan.save_generic_error'));
        },
      });
    }
  }

  private showSaveFeedback(msg: string) {
    this.saveFeedback.set(msg);
    setTimeout(() => {
      if (this.saveFeedback() === msg) this.saveFeedback.set(null);
    }, 2500);
  }

  // ── Verwerfen-Dialog ───────────────────────────────────────────────────
  askDiscardChanges() {
    // Wenn unten im Editor, aber nichts drauf, direkt schließen
    if (!this.hasAnyContent()) {
      this.closeEditor();
      return;
    }
    this.discardDialogOpen.set(true);
  }

  cancelDiscard() {
    this.discardDialogOpen.set(false);
  }

  confirmDiscard() {
    this.discardDialogOpen.set(false);
    this.closeEditor();
  }

  // ── Raum löschen ──────────────────────────────────────────────────────────
  openDeleteConfirm() {
    this.deleteConfirmOpen.set(true);
  }

  cancelDelete() {
    this.deleteConfirmOpen.set(false);
    this.deleteError.set(null);
    this.deleteBlockedCount.set(null);
  }

  confirmDeleteRoom(force = false) {
    const id = this.editingRoomId();
    if (!id) return;
    this.deleteError.set(null);
    this.deleteBlockedCount.set(null);
    this.roomsService.removeRoom(id, force).subscribe({
      next: () => {
        this.deleteConfirmOpen.set(false);
        this.closeEditor();
      },
      error: (err) => {
        if (err?.status === 409 && err?.error?.reservationCount != null) {
          this.deleteBlockedCount.set(err.error.reservationCount);
        } else {
          const msg = err?.error?.error ?? this.translate.instant('restaurant_plan.delete_room_error');
          this.deleteError.set(msg);
        }
      },
    });
  }

  // ── Raum sperren — Modal ─────────────────────────────────────────────────
  openBlockModal() {
    const id = this.editingRoomId();
    if (!id) return;

    const today = localDateIso();
    this.blockScope     = 'room';
    this.blockTableId   = null;
    this.blockDateFrom  = today;
    this.blockDateTo    = today;
    this.blockFullDay   = true;
    this.blockTimeFrom  = '';
    this.blockTimeTo    = '';
    this.blockReason    = '';
    this.blockError.set(null);
    this.blockAffectedReservations.set([]);

    this.loadBlocksForRoom(id);
    this.blockModalOpen.set(true);
  }

  closeBlockModal() {
    this.blockModalOpen.set(false);
  }

  saveBlock() {
    const id = this.editingRoomId();
    if (!id) return;

    if (!this.blockDateFrom || !this.blockDateTo) {
      this.blockError.set(this.translate.instant('restaurant_plan.block_date_required'));
      return;
    }
    if (!this.blockFullDay && (!this.blockTimeFrom || !this.blockTimeTo)) {
      this.blockError.set(this.translate.instant('restaurant_plan.block_time_required'));
      return;
    }
    if (this.blockScope === 'table' && !this.blockTableId) {
      this.blockError.set(this.translate.instant('restaurant_plan.block_table_required'));
      return;
    }

    this.blockSaving.set(true);
    this.blockError.set(null);
    this.blockAffectedReservations.set([]);

    if (this.blockScope === 'table' && this.blockTableId) {
      this.tableBlockSvc.addBlock(id, {
        tableId:  this.blockTableId,
        dateFrom: this.blockDateFrom,
        dateTo:   this.blockDateTo,
        fullDay:  this.blockFullDay,
        timeFrom: this.blockFullDay ? undefined : this.blockTimeFrom,
        timeTo:   this.blockFullDay ? undefined : this.blockTimeTo,
        reason:   this.blockReason.trim() || undefined,
      }).subscribe({
        next: ({ affected }) => {
          this.blockSaving.set(false);
          this.tableBlocksForRoom.set(this.tableBlockSvc.blocksForRoom(id));
          this.blockAffectedReservations.set(affected);
          this.blockDateFrom = localDateIso();
          this.blockDateTo   = this.blockDateFrom;
          this.blockReason   = '';
        },
        error: () => {
          this.blockSaving.set(false);
          this.blockError.set(this.translate.instant('restaurant_plan.block_save_error'));
        },
      });
      return;
    }

    this.roomBlocksSvc.createBlock(id, {
      date_from: this.blockDateFrom,
      date_to:   this.blockDateTo,
      full_day:  this.blockFullDay,
      time_from: this.blockFullDay ? undefined : this.blockTimeFrom,
      time_to:   this.blockFullDay ? undefined : this.blockTimeTo,
      reason:    this.blockReason.trim() || undefined,
    }).subscribe({
      next: ({ block, affected }) => {
        this.blockSaving.set(false);
        this.venueBlocks.update(bs => [...bs, block]);
        this.blockAffectedReservations.set(affected);
        this.blockDateFrom = localDateIso();
        this.blockDateTo   = this.blockDateFrom;
        this.blockReason   = '';
      },
      error: () => {
        this.blockSaving.set(false);
        this.blockError.set(this.translate.instant('restaurant_plan.block_save_error'));
      },
    });
  }

  /** Öffnet die Sicherheitsabfrage vor dem Aufheben einer Sperrung. */
  requestUnblock(scope: 'room' | 'table', blockId: string) {
    this.unblockConfirm.set({ scope, id: blockId });
  }

  cancelUnblock() {
    this.unblockConfirm.set(null);
  }

  /** Nach Bestätigung der Abfrage: tatsächliches Löschen der Sperrung. */
  confirmUnblock() {
    const c = this.unblockConfirm();
    if (!c) return;
    this.unblockConfirm.set(null);
    if (c.scope === 'room') this.removeBlock(c.id);
    else this.removeTableBlock(c.id);
  }

  private removeBlock(blockId: string) {
    const id = this.editingRoomId();
    if (!id) return;
    this.roomBlocksSvc.deleteBlock(id, blockId).subscribe(() => {
      this.venueBlocks.update(bs => bs.filter(b => b.id !== blockId));
      this.roomsService.load().subscribe();
    });
  }

  private removeTableBlock(blockId: string) {
    const id = this.editingRoomId();
    if (!id) return;
    this.tableBlockSvc.removeBlock(id, blockId).subscribe(() => {
      this.tableBlocksForRoom.set(this.tableBlockSvc.blocksForRoom(id));
    });
  }

  liftAllActiveBlocks() {
    const id = this.editingRoomId();
    if (!id) return;
    const room = this.roomsService.getRoom(id);
    if (!room?.activeBlockIds?.length) return;

    const deletes = room.activeBlockIds.map(bid =>
      this.roomBlocksSvc.deleteBlock(id, bid)
    );
    let done = 0;
    deletes.forEach(obs => obs.subscribe(() => {
      done++;
      if (done === deletes.length) {
        this.venueBlocks.update(bs => bs.filter(b => !room.activeBlockIds.includes(b.id)));
        this.roomsService.load().subscribe();
      }
    }));
  }

  // ── Selektion ─────────────────────────────────────────────────────────────

  // Maus-Pan: Klick-und-Ziehen auf freier Fläche verschiebt den Plan (Finger
  // und Trackpad laufen über onTouch*/onCanvasWheel). Ein Klick auf freie
  // Fläche hat hier aber schon eine Bedeutung (ausgewählten Tisch dorthin
  // setzen bzw. Auswahl aufheben) — deshalb erst ab 4px Bewegung als Pan
  // werten und den Klick sonst beim Loslassen wie bisher ausführen.
  // Freie Fläche = Canvas selbst ODER .canvas-inner (überdeckt den Canvas
  // vollständig, wie bei onTouchStart). Der bisherige Klick-Effekt bleibt
  // auf den Canvas selbst beschränkt (tap), so wie vorher.
  private mousePan: { startX: number; startY: number; lastX: number; lastY: number; moved: boolean; tap: boolean } | null = null;

  onCanvasMouseDown(event: PointerEvent) {
    const target = event.target as HTMLElement;
    const onCanvas = target === this.canvasRef.nativeElement;
    const onFree   = onCanvas || target.classList.contains('canvas-inner');

    if (onFree && event.pointerType === 'mouse' && event.button === 0 && this.planPanEnabled()) {
      event.preventDefault();
      this.mousePan = { startX: event.clientX, startY: event.clientY, lastX: event.clientX, lastY: event.clientY, moved: false, tap: onCanvas };
      return;
    }
    if (!onCanvas) return;
    this.applyCanvasTap(event.clientX, event.clientY);
  }

  /** Klick/Tipp auf freie Fläche: ausgewählten Tisch dorthin setzen bzw. Auswahl aufheben. */
  private applyCanvasTap(clientX: number, clientY: number): void {
    const selectedTable = this.selectedTableId();
    if (selectedTable !== null) {
      // Ausgewählten Tisch zur angeklickten Stelle verschieben (zentriert)
      const { x: cx, y: cy } = this.clientToWorld(clientX, clientY);
      this.placedTables.update(ts => ts.map(t => {
        if (t.id !== selectedTable) return t;
        const { w, h } = this.getTableSize(t.type);
        return { ...t,
          x: cx - (w * t.scale) / 2,
          y: cy - (h * t.scale) / 2 };
      }));
      this.checkMerge(selectedTable);
      this.selectedTableId.set(null);
      return;
    }

    // Kein Tisch ausgewählt → alles deselektieren
    this.selectedWallId.set(null);
    this.selectedDecorId.set(null);
    this.editingSeatsId.set(null);
  }

  // ── Maus-Rad Zoom ────────────────────────────────────────────────────────

  onCanvasWheel(event: WheelEvent) {
    event.preventDefault();

    if (event.ctrlKey) {
      if (!this.planZoomEnabled()) return;
      // Trackpad-Pinch oder Ctrl+Scroll → Zoom um Cursor-Position
      const rect   = this.canvasRef.nativeElement.getBoundingClientRect();
      const mx     = event.clientX - rect.left;
      const my     = event.clientY - rect.top;
      const factor = event.deltaY < 0 ? 1.1 : 1 / 1.1;
      const newZ   = Math.min(this.ZOOM_MAX, Math.max(this.ZOOM_MIN, this.zoom() * factor));
      this.panX.update(p => mx - (mx - p) * (newZ / this.zoom()));
      this.panY.update(p => my - (my - p) * (newZ / this.zoom()));
      this.zoom.set(+newZ.toFixed(3));
    } else {
      // Zwei-Finger-Scroll (Trackpad) oder Mausrad → Pan
      if (!this.planPanEnabled()) return;
      this.panX.update(p => p - event.deltaX);
      this.panY.update(p => p - event.deltaY);
    }
  }

  // ── Touch-Pan (2-Finger oder leerer Canvas 1-Finger) ─────────────────────

  private touchPan: { id: number; lastX: number; lastY: number } | null = null;
  private pinch: { id0: number; id1: number; lastDist: number; lastMidX: number; lastMidY: number } | null = null;

  @HostListener('touchstart', ['$event'])
  onTouchStart(event: TouchEvent) {
    if (!this.isEditing()) return;
    // Nur pan, wenn kein Drag aktiv
    if (this.activeDrag) return;

    if (event.touches.length === 2) {
      if (!this.planZoomEnabled() && !this.planPanEnabled()) return;
      event.preventDefault();
      const t0 = event.touches[0], t1 = event.touches[1];
      const dist = Math.hypot(t1.clientX - t0.clientX, t1.clientY - t0.clientY);
      const midX = (t0.clientX + t1.clientX) / 2;
      const midY = (t0.clientY + t1.clientY) / 2;
      this.pinch = { id0: t0.identifier, id1: t1.identifier, lastDist: dist, lastMidX: midX, lastMidY: midY };
      this.touchPan = null;
    } else if (event.touches.length === 1) {
      const target = event.target as HTMLElement;
      // 1-Finger-Pan nur auf dem Canvas-Hintergrund (nicht auf Elementen)
      if (this.planPanEnabled() && (target === this.canvasRef.nativeElement || target.classList.contains('canvas-inner'))) {
        const t = event.touches[0];
        this.touchPan = { id: t.identifier, lastX: t.clientX, lastY: t.clientY };
      }
    }
  }

  @HostListener('touchmove', ['$event'])
  onTouchMove(event: TouchEvent) {
    if (!this.isEditing()) return;

    if (this.pinch && event.touches.length === 2) {
      event.preventDefault();
      const t0 = Array.from(event.touches).find(t => t.identifier === this.pinch!.id0);
      const t1 = Array.from(event.touches).find(t => t.identifier === this.pinch!.id1);
      if (!t0 || !t1) return;
      const rect    = this.canvasRef.nativeElement.getBoundingClientRect();
      const dist    = Math.hypot(t1.clientX - t0.clientX, t1.clientY - t0.clientY);
      const midX    = (t0.clientX + t1.clientX) / 2 - rect.left;
      const midY    = (t0.clientY + t1.clientY) / 2 - rect.top;
      const scale   = dist / this.pinch.lastDist;
      if (this.planZoomEnabled()) {
        const newZ    = Math.min(this.ZOOM_MAX, Math.max(this.ZOOM_MIN, this.zoom() * scale));
        this.panX.update(p => midX - (midX - p) * (newZ / this.zoom()));
        this.panY.update(p => midY - (midY - p) * (newZ / this.zoom()));
        this.zoom.set(+newZ.toFixed(3));
      }
      // Pan vom Pinch-Mittelpunkt
      if (this.planPanEnabled()) {
        const dmx = midX - (this.pinch.lastMidX - rect.left);
        const dmy = midY - (this.pinch.lastMidY - rect.top);
        this.panX.update(p => p + dmx);
        this.panY.update(p => p + dmy);
      }
      this.pinch.lastDist = dist;
      this.pinch.lastMidX = t0.clientX + (t1.clientX - t0.clientX) / 2;
      this.pinch.lastMidY = t0.clientY + (t1.clientY - t0.clientY) / 2;
    } else if (this.touchPan && event.touches.length === 1) {
      const t = Array.from(event.touches).find(t => t.identifier === this.touchPan!.id);
      if (!t) return;
      if (!this.activeDrag) {
        event.preventDefault();
        this.panX.update(p => p + t.clientX - this.touchPan!.lastX);
        this.panY.update(p => p + t.clientY - this.touchPan!.lastY);
      }
      this.touchPan.lastX = t.clientX;
      this.touchPan.lastY = t.clientY;
    }
  }

  @HostListener('touchend', ['$event'])
  onTouchEnd(_event: TouchEvent) {
    this.pinch    = null;
    this.touchPan = null;
  }

  // ── Tisch-Dimensionen ─────────────────────────────────────────────────────

  getTableSize(type: TableType): { w: number; h: number } {
    return type === 'long' ? { w: 140, h: 70 } : { w: 70, h: 70 };
  }

  getTableCenter(t: PlacedTable): { x: number; y: number } {
    const { w, h } = this.getTableSize(t.type);
    return { x: t.x + (w * t.scale) / 2, y: t.y + (h * t.scale) / 2 };
  }

  // ── Dekor-Dimensionen ─────────────────────────────────────────────────────

  /**
   * Native ViewBox-Größe je Dekor-Typ (vor Skalierung).
   * Wide-Elemente (Bar, Bühne, Sofa): 140x70.
   * Fenster (Wand-ähnlich):           140x32.
   * Alles andere quadratisch:          70x70.
   */
  getDecorSize(type: DecorType, text?: string): { w: number; h: number } {
    if (type === 'bar' || type === 'stage' || type === 'sofa') return { w: 140, h: 70 };
    if (type === 'window') return { w: 140, h: 32 };
    if (type === 'label') return { w: getLabelWidth(text), h: 40 };
    return { w: 70, h: 70 };
  }

  getDecorCenter(d: PlacedDecor): { x: number; y: number } {
    const { w, h } = this.getDecorSize(d.type, d.text);
    return { x: d.x + (w * d.scale) / 2, y: d.y + (h * d.scale) / 2 };
  }

  /** True, wenn der Typ aus der Palette ein Dekor-Typ ist. */
  private isDecorType(t: unknown): t is DecorType {
    return typeof t === 'string'
      && ['plant','pillar','door','window','stairs','wc','entrance','bar','stage','coatrack','sofa','cashier','label'].includes(t);
  }

  // ── Palette → Canvas ──────────────────────────────────────────────────────

  /** Typ des gerade aus der Palette gezogenen Elements (Pointer-Methode). */
  private palettePointerType: TableType | 'wall' | DecorType | null = null;

  /**
   * Pointer-Down auf Palette-Item: merkt sich den Typ.
   * Sobald der Cursor in den Canvas kommt (pointermove), wird das Element
   * sofort platziert und der normale Drag-Modus aktiviert.
   */
  onPalettePointerDown(event: PointerEvent, type: TableType | 'wall' | DecorType) {
    // Drag-API weiterhin aktiv lassen (Fallback)
    this.palettePointerType = type;
  }

  onPaletteDragStart(event: DragEvent, type: TableType | 'wall' | DecorType) {
    this.dragFromPalette = type;
    event.dataTransfer!.effectAllowed = 'copy';
  }

  onCanvasDragOver(event: DragEvent) {
    event.preventDefault();
    event.dataTransfer!.dropEffect = 'copy';
  }

  onCanvasDrop(event: DragEvent) {
    event.preventDefault();
    // Falls bereits per Pointer platziert, nichts tun
    if (!this.dragFromPalette) return;
    const { x: cx, y: cy } = this.clientToWorld(event.clientX, event.clientY);

    if (this.dragFromPalette === 'wall') {
      this.placedWalls.update(ws => [...ws, { id: this.nextId++, x: cx, y: cy, length: 120, rotation: 0 }]);
    } else if (this.isDecorType(this.dragFromPalette)) {
      const type = this.dragFromPalette;
      const { w, h } = this.getDecorSize(type);
      this.placedDecors.update(ds => [...ds, {
        id: this.nextId++, type,
        x: Math.max(0, cx - w / 2), y: Math.max(0, cy - h / 2),
        rotation: 0, scale: 1,
      }]);
    } else {
      const type = this.dragFromPalette as TableType;
      const { w, h } = this.getTableSize(type);
      this.placedTables.update(ts => [...ts, {
        id: this.nextTableId(), type,
        x: Math.max(0, cx - w / 2), y: Math.max(0, cy - h / 2),
        rotation: 0, scale: 1,
        seats: type === 'long' ? 6 : 4,
      }]);
    }
    this.dragFromPalette = null;
    this.palettePointerType = null;
  }

  // ── Tisch: Verschieben ────────────────────────────────────────────────────

  onTableMouseDown(event: PointerEvent, id: number) {
    event.preventDefault(); event.stopPropagation();

    // Kombinieren-Modus aktiv: Klick auf einen (anderen) Tisch verknüpft
    // beide statt eine Verschiebung zu starten.
    const linkSource = this.combineLinkSourceId();
    if (linkSource !== null) {
      if (linkSource !== id) this.toggleCombinable(linkSource, id);
      this.combineLinkSourceId.set(null);
      return;
    }

    this.selectedTableId.set(id);
    this.selectedWallId.set(null);
    this.selectedDecorId.set(null);
    this.editingSeatsId.set(null);
    const table = this.placedTables().find(t => t.id === id)!;
    const w = this.clientToWorld(event.clientX, event.clientY);
    this.activeDrag = { mode: 'move-table', id,
      offsetX: w.x - table.x,
      offsetY: w.y - table.y };
  }

  // ── Tisch: Drehen & Skalieren ─────────────────────────────────────────────

  onRotateHandleMouseDown(event: PointerEvent, id: number, kind: 'table' | 'wall' | 'decor') {
    event.preventDefault(); event.stopPropagation();
    const rect = this.canvasRef.nativeElement.getBoundingClientRect();
    const z    = this.zoom();
    const px   = this.panX();
    const py   = this.panY();
    let cx: number, cy: number, startRotation: number;

    if (kind === 'table') {
      const t  = this.placedTables().find(t => t.id === id)!;
      const c  = this.getTableCenter(t);
      cx = c.x * z + px + rect.left; cy = c.y * z + py + rect.top;
      startRotation = t.rotation;
    } else if (kind === 'wall') {
      const w  = this.placedWalls().find(w => w.id === id)!;
      cx = w.x * z + px + rect.left; cy = w.y * z + py + rect.top;
      startRotation = w.rotation;
    } else {
      const d  = this.placedDecors().find(d => d.id === id)!;
      const c  = this.getDecorCenter(d);
      cx = c.x * z + px + rect.left; cy = c.y * z + py + rect.top;
      startRotation = d.rotation;
    }

    this.activeDrag = { mode: 'rotate', id, kind, cx, cy,
      startAngle:    Math.atan2(event.clientY - cy, event.clientX - cx),
      startRotation };
  }

  onResizeHandleMouseDown(event: PointerEvent, id: number, kind: 'table' | 'decor' = 'table') {
    event.preventDefault(); event.stopPropagation();
    const rect = this.canvasRef.nativeElement.getBoundingClientRect();
    const z    = this.zoom();
    const px   = this.panX();
    const py   = this.panY();
    let cx: number, cy: number, startScale: number;

    if (kind === 'table') {
      const t = this.placedTables().find(t => t.id === id)!;
      const c = this.getTableCenter(t);
      cx = c.x * z + px + rect.left; cy = c.y * z + py + rect.top;
      startScale = t.scale;
    } else {
      const d = this.placedDecors().find(d => d.id === id)!;
      const c = this.getDecorCenter(d);
      cx = c.x * z + px + rect.left; cy = c.y * z + py + rect.top;
      startScale = d.scale;
    }

    this.activeDrag = { mode: 'resize', id, kind, cx, cy,
      startScale,
      startDist:  Math.hypot(event.clientX - cx, event.clientY - cy) };
  }

  // ── Tisch: Entfernen & Sitzplätze ─────────────────────────────────────────

  /**
   * Ermittelt alle transitiv über `mergedWith` verbundenen Tische (inkl. sich
   * selbst) per Graph-Traversierung. `mergedWith` ist normalerweise streng
   * paarweise (checkMerge() erlaubt keine 3er-Ketten), aber bei
   * inkonsistenten/importierten Layouts kann diese Invariante verletzt sein —
   * eine reine 1-Schritt-Suche würde dann verwaiste Referenzen übersehen.
   */
  private getMergedGroup(tableId: number, tables: PlacedTable[]): number[] {
    const ids = new Set<number>([tableId]);
    let changed = true;
    while (changed) {
      changed = false;
      for (const t of tables) {
        if (ids.has(t.id) && t.mergedWith !== undefined && !ids.has(t.mergedWith)) {
          ids.add(t.mergedWith);
          changed = true;
        }
        if (t.mergedWith !== undefined && ids.has(t.mergedWith) && !ids.has(t.id)) {
          ids.add(t.id);
          changed = true;
        }
      }
    }
    return Array.from(ids);
  }

  removeTable(event: Event, id: number) {
    event.stopPropagation();
    // Ggf. gemergte Partner lösen (ganze transitive Gruppe, nicht nur einen)
    const tables = this.placedTables();
    const group = this.getMergedGroup(id, tables).filter(gid => gid !== id);
    if (group.length) {
      this.placedTables.update(ts => ts.map(t =>
        group.includes(t.id) ? { ...t, mergedWith: undefined, originalSeats: undefined } : t
      ));
    }
    // Verwaiste combinableWith-Referenzen auf den gelöschten Tisch bereinigen
    // (sonst bleibt seine ID in anderen Tischen "hängen" und wird als
    // Phantom-Tisch persistiert/im Backend-Fallback fälschlich berücksichtigt).
    this.placedTables.update(ts => ts.map(t =>
      t.combinableWith?.includes(id)
        ? { ...t, combinableWith: t.combinableWith.filter(cid => cid !== id) }
        : t
    ));
    this.placedTables.update(ts => ts.filter(t => t.id !== id));
    this.selectedTableId.set(null);
    this.normalizeLayoutOrigin();
  }

  openSeatsEdit(event: Event, id: number) {
    event.stopPropagation();
    this.editingSeatsId.set(id);
    setTimeout(() => {
      const input = this.canvasRef.nativeElement.querySelector('.seats-popup__input') as HTMLInputElement;
      input?.focus(); input?.select();
    }, 0);
  }

  onSeatsKeydown(event: KeyboardEvent, id: number) {
    if (event.key === 'Enter')  this.applySeats(id, (event.target as HTMLInputElement).value);
    if (event.key === 'Escape') this.editingSeatsId.set(null);
  }

  onSeatsBlur(event: FocusEvent, id: number) {
    this.applySeats(id, (event.target as HTMLInputElement).value);
  }

  private applySeats(id: number, raw: string) {
    const seats = Math.max(1, Math.min(20, parseInt(raw) || 4));
    this.placedTables.update(ts => ts.map(t => t.id === id ? { ...t, seats } : t));
    this.editingSeatsId.set(null);
  }

  // ── Frei definierbare Tischnummer ───────────────────────────────────────
  //
  // `displayNumber` ist unabhängig von der internen, technischen `id` — die
  // `id` bleibt intern unverändert (wird z. B. für Reservierungs-Zuordnung
  // genutzt), `displayNumber` ist rein die dem Gastronomen frei überlassene
  // Beschriftung (z. B. passend zum eigenen Kassensystem, auch "A1" o. Ä.
  // möglich). Ist sie leer, wird überall `id` als Anzeige-Fallback genutzt.

  /** Anzeigewert für einen Tisch: eigene Nummer, sonst die technische id. */
  getDisplayNumber(table: PlacedTable): string {
    const custom = table.displayNumber?.trim();
    return custom ? custom : String(table.id);
  }

  /** Wie getDisplayNumber, aber ausgehend von einer reinen Tisch-id (z. B.
   *  aus TableBlock.tableId) — sucht den Tisch in placedTables(). */
  getDisplayNumberById(id: number): string {
    const t = this.placedTables().find(x => x.id === id);
    return t ? this.getDisplayNumber(t) : String(id);
  }

  /**
   * Nächste freie technische id für einen NEUEN Tisch — zieht aus dem
   * geteilten `nextId`-Zähler, überspringt dabei aber Werte, deren
   * String-Form bereits als `displayNumber` (oder id-Fallback) eines
   * bestehenden Tisches im selben Raum vergeben ist. Verhindert, dass ein
   * frisch platzierter Tisch stillschweigend dieselbe Nummer zeigt wie ein
   * Tisch mit manuell vergebener Nummer (siehe applyDisplayNumber — die
   * dortige Kollisionsprüfung greift nur bei manueller Bearbeitung, nicht
   * bei automatisch vergebenen ids).
   */
  private nextTableId(): number {
    const taken = new Set(this.placedTables().map(t => this.getDisplayNumber(t).toLowerCase()));
    let candidate = this.nextId++;
    while (taken.has(String(candidate).toLowerCase())) {
      candidate = this.nextId++;
    }
    return candidate;
  }

  /** Fehlermeldung, falls die zuletzt eingegebene Tischnummer im selben Raum
   *  schon vergeben ist (z. B. an eine andere freie Nummer oder die
   *  Fallback-id eines anderen Tisches). Wird unter dem Eingabefeld gezeigt,
   *  solange sie gesetzt ist — der Bearbeitungsmodus bleibt dabei offen. */
  numberError = signal<string | null>(null);

  openNumberEdit(event: Event, id: number) {
    event.stopPropagation();
    this.numberError.set(null);
    this.editingNumberId.set(id);
    setTimeout(() => {
      const input = this.canvasRef.nativeElement.querySelector('.table-number__input') as HTMLInputElement;
      input?.focus(); input?.select();
    }, 0);
  }

  onNumberKeydown(event: KeyboardEvent, id: number) {
    if (event.key === 'Enter')  this.applyDisplayNumber(id, (event.target as HTMLInputElement).value);
    if (event.key === 'Escape') { this.numberError.set(null); this.editingNumberId.set(null); }
  }

  onNumberBlur(event: FocusEvent, id: number) {
    this.applyDisplayNumber(id, (event.target as HTMLInputElement).value);
  }

  /**
   * Prüft vor dem Speichern, ob die Nummer (oder — falls leer — die auf die
   * id zurückfallende Anzeige) mit einem ANDEREN Tisch im selben Raum
   * kollidiert. Räume sind unabhängig voneinander: `placedTables()` enthält
   * immer nur die Tische des gerade bearbeiteten Raums, "4" in Raum A und "4"
   * in Raum B sind also automatisch kein Konflikt. Bei Kollision wird NICHT
   * gespeichert, stattdessen bleibt der Bearbeitungsmodus offen und
   * `numberError` zeigt eine Meldung an.
   */
  private applyDisplayNumber(id: number, raw: string) {
    const trimmed  = raw.trim().slice(0, 6);
    const effective = trimmed || String(id);

    const conflict = this.placedTables().some(t =>
      t.id !== id && this.getDisplayNumber(t).toLowerCase() === effective.toLowerCase(),
    );
    if (conflict) {
      this.numberError.set(`Tischnummer „${effective}" ist in diesem Raum schon vergeben.`);
      return;
    }

    this.numberError.set(null);
    this.placedTables.update(ts => ts.map(t =>
      t.id === id ? { ...t, displayNumber: trimmed || undefined } : t
    ));
    this.editingNumberId.set(null);
  }

  // ── Sitzplatzpositionen ───────────────────────────────────────────────────

  getSeatPositions(count: number): Array<{ x: number; y: number }> {
    return Array.from({ length: count }, (_, i) => {
      const a = (2 * Math.PI * i / count) - Math.PI / 2;
      return { x: +(35 + 31 * Math.cos(a)).toFixed(1), y: +(35 + 31 * Math.sin(a)).toFixed(1) };
    });
  }

  getLongTableSeatPositions(count: number): Array<{ x: number; y: number }> {
    const tableLeft = 8, tableRight = 132;
    const w = tableRight - tableLeft;
    const topCount    = Math.ceil(count / 2);
    const bottomCount = Math.floor(count / 2);
    const positions: Array<{ x: number; y: number }> = [];
    for (let i = 0; i < topCount; i++)
      positions.push({ x: +(tableLeft + w / (topCount + 1) * (i + 1)).toFixed(1), y: 5 });
    for (let i = 0; i < bottomCount; i++)
      positions.push({ x: +(tableLeft + w / (bottomCount + 1) * (i + 1)).toFixed(1), y: 65 });
    return positions;
  }

  // ── Zusammenstellen: Erkennung ────────────────────────────────────────────

  private checkMerge(movedId: number) {
    const tables = this.placedTables();
    const moved  = tables.find(t => t.id === movedId);
    if (!moved || moved.mergedWith !== undefined) return;

    for (const other of tables) {
      if (other.id === movedId || other.mergedWith !== undefined) continue;
      if (this.tablesOverlap(moved, other)) {
        this.mergeSeatsInput = moved.seats + other.seats;
        this.mergeConfirmDialog.set({
          movingId:       movedId,
          targetId:       other.id,
          originalSeatsA: moved.seats,
          originalSeatsB: other.seats,
        });
        return;
      }
    }
  }

  private tablesOverlap(a: PlacedTable, b: PlacedTable): boolean {
    const ca = this.getTableCenter(a);
    const cb = this.getTableCenter(b);
    const { w: aw, h: ah } = this.getTableSize(a.type);
    const { w: bw, h: bh } = this.getTableSize(b.type);
    const threshold = (Math.max(aw, ah) * a.scale + Math.max(bw, bh) * b.scale) / 2 * 0.65;
    return Math.hypot(ca.x - cb.x, ca.y - cb.y) < threshold;
  }

  // ── Zusammenstellen: Dialoge ──────────────────────────────────────────────

  confirmMerge() {
    const data = this.mergeConfirmDialog();
    if (!data) return;
    this.mergeConfirmDialog.set(null);
    this.mergeSeatsDialog.set(data);
    setTimeout(() => {
      const input = document.querySelector('.dialog__seats-input') as HTMLInputElement;
      input?.focus(); input?.select();
    }, 0);
  }

  cancelMerge() {
    this.mergeConfirmDialog.set(null);
    this.mergeSeatsDialog.set(null);
  }

  confirmMergeSeats() {
    const data  = this.mergeSeatsDialog();
    if (!data) return;
    const total  = Math.max(2, Math.min(40, this.mergeSeatsInput));
    const seatsA = Math.ceil(total / 2);
    const seatsB = Math.floor(total / 2);

    this.placedTables.update(ts => ts.map(t => {
      if (t.id === data.movingId)
        return { ...t, mergedWith: data.targetId, seats: seatsA, originalSeats: data.originalSeatsA, combinableWith: t.combinableWith?.filter(id => id !== data.targetId) };
      if (t.id === data.targetId)
        return { ...t, mergedWith: data.movingId, seats: seatsB, originalSeats: data.originalSeatsB, combinableWith: t.combinableWith?.filter(id => id !== data.movingId) };
      return t;
    }));
    this.mergeSeatsDialog.set(null);
    this.autoSaveLayout();
  }

  // ── Auseinander stellen ───────────────────────────────────────────────────

  onSplitClick(event: Event, tableId: number) {
    event.stopPropagation();
    this.splitDialog.set(tableId);
  }

  /** Split-Handle direkt am ausgewählten zusammengestellten Tisch */
  onSplitHandleClick(event: Event, tableId: number) {
    event.stopPropagation();
    this.splitDialog.set(tableId);
  }

  confirmSplit() {
    const id = this.splitDialog();
    if (id === null) return;
    const tables = this.placedTables();
    const table  = tables.find(t => t.id === id);
    if (!table) return;

    // Ganze transitiv verbundene Gruppe trennen — sonst bleiben bei mehr als
    // 2 gemergten Tischen verwaiste mergedWith-Referenzen zurück.
    const groupIds = this.getMergedGroup(id, tables);

    this.placedTables.update(ts => ts.map(t => {
      if (groupIds.includes(t.id))
        return { ...t, mergedWith: undefined, seats: t.originalSeats ?? t.seats, originalSeats: undefined };
      return t;
    }));
    this.splitDialog.set(null);
    this.selectedTableId.set(null);
    this.autoSaveLayout();
  }

  cancelSplit() { this.splitDialog.set(null); }

  /** Speichert das aktuelle Layout still im Hintergrund (kein Dialog, kein Name-Check). */
  private autoSaveLayout(): void {
    const id = this.editingRoomId();
    if (!id) return;
    this.roomsService.updateRoom(id, {
      tables: this.placedTables(),
      walls:  this.placedWalls(),
      decors: this.placedDecors(),
    }).subscribe({
      error: () => console.warn('Auto-Speichern fehlgeschlagen'),
    });
  }

  // ── Kombinierbare Tische (für große Reservierungen) ───────────────────────

  /**
   * Startet/beendet den Kombinieren-Modus für den ausgewählten Tisch.
   * Ein erneuter Klick auf denselben Tisch oder Escape bricht ab.
   */
  onCombineHandleClick(event: Event, id: number) {
    event.stopPropagation();
    this.combineLinkSourceId.set(this.combineLinkSourceId() === id ? null : id);
  }

  cancelCombineLink() {
    this.combineLinkSourceId.set(null);
  }

  /** Verknüpft (oder trennt, falls bereits verknüpft) zwei Tische bidirektional. */
  toggleCombinable(aId: number, bId: number) {
    const tableA = this.placedTables().find(t => t.id === aId);
    const isLinked = tableA?.combinableWith?.includes(bId) ?? false;
    // Ein physisch zusammengestellter (mergedWith) Tisch braucht keinen
    // combinableWith-Fallback zum selben Partner — beide Features würden sich
    // sonst semantisch widersprechen. Neues Verknüpfen wird daher blockiert,
    // solange die beiden Tische bereits gemerged sind.
    if (!isLinked && (tableA?.mergedWith === bId || this.placedTables().find(t => t.id === bId)?.mergedWith === aId)) {
      return;
    }
    this.placedTables.update(ts => ts.map(t => {
      if (t.id !== aId && t.id !== bId) return t;
      const otherId = t.id === aId ? bId : aId;
      const current = t.combinableWith ?? [];
      const next = isLinked
        ? current.filter(id => id !== otherId)
        : [...current, otherId];
      return { ...t, combinableWith: next };
    }));
    this.autoSaveLayout();
  }

  /** Trennt eine bestehende Kombinierbar-Verknüpfung (Klick auf die Badge). */
  onUncombineClick(event: Event, aId: number, bId: number) {
    event.stopPropagation();
    this.toggleCombinable(aId, bId);
  }

  /** Alle kombinierbaren Tisch-Paare, für die Verbindungslinien im Editor. */
  getCombinablePairs(): Array<{ a: PlacedTable; b: PlacedTable }> {
    const tables = this.placedTables();
    const pairs: Array<{ a: PlacedTable; b: PlacedTable }> = [];
    const seen = new Set<string>();
    for (const t of tables) {
      for (const otherId of t.combinableWith ?? []) {
        const key = [t.id, otherId].sort((x, y) => x - y).join('-');
        if (seen.has(key)) continue;
        seen.add(key);
        const other = tables.find(o => o.id === otherId);
        if (other) pairs.push({ a: t, b: other });
      }
    }
    return pairs;
  }

  /**
   * Gruppiert alle über `combinableWith` verbundenen Tische zu ihrer
   * jeweiligen vollständigen Kombinations-Gruppe (transitiver Abschluss,
   * nicht nur direkte Paare — z. B. wenn A–B und B–C verknüpft sind, gehören
   * A, B und C zur selben Gruppe). Nur Gruppen ab 2 Tischen werden geliefert.
   * Grundlage für die Header-Übersicht "Welche Tische sind kombiniert?".
   */
  getCombinationGroups(): Array<{ tableIds: number[]; totalSeats: number }> {
    const tables = this.placedTables();
    const visited = new Set<number>();
    const groups: Array<{ tableIds: number[]; totalSeats: number }> = [];

    for (const t of tables) {
      if (visited.has(t.id) || !t.combinableWith?.length) continue;

      const groupIds = new Set<number>([t.id]);
      let changed = true;
      while (changed) {
        changed = false;
        for (const gid of Array.from(groupIds)) {
          const gt = tables.find(x => x.id === gid);
          // Ausgehende Kanten: nur echte, noch existierende Tische aufnehmen
          // (verhindert Phantom-Chips im Overview, falls doch mal eine
          // verwaiste ID im Layout übrig bleibt, z. B. aus alten Daten).
          for (const neighborId of gt?.combinableWith ?? []) {
            if (!groupIds.has(neighborId) && tables.some(x => x.id === neighborId)) {
              groupIds.add(neighborId);
              changed = true;
            }
          }
          // Eingehende Kanten: analog zu getMergedGroup() auch bei
          // asymmetrisch verlinkten Daten (A→B ohne B→A) robust gruppieren.
          for (const other of tables) {
            if (!groupIds.has(other.id) && other.combinableWith?.includes(gid)) {
              groupIds.add(other.id);
              changed = true;
            }
          }
        }
      }

      groupIds.forEach(id => visited.add(id));
      if (groupIds.size < 2) continue;

      const tableIds = Array.from(groupIds).sort((a, b) => a - b);
      const totalSeats = tableIds.reduce((sum, id) => sum + (tables.find(x => x.id === id)?.seats ?? 0), 0);
      groups.push({ tableIds, totalSeats });
    }

    return groups;
  }

  openCombineOverview() {
    // Andere Dialoge/Modi schließen: der Header-Button bleibt auch bei
    // offenem Block-/Merge-/Split-Dialog klickbar, da er außerhalb des
    // dafür zuständigen Backdrop-Bereichs liegt. Ohne diese Absicherung
    // könnten zwei Dialoge gleichzeitig sichtbar sein.
    this.blockModalOpen.set(false);
    this.mergeConfirmDialog.set(null);
    this.mergeSeatsDialog.set(null);
    this.splitDialog.set(null);
    this.combineLinkSourceId.set(null);
    this.combineOverviewOpen.set(true);
  }
  closeCombineOverview() { this.combineOverviewOpen.set(false); }

  openHelp() { this.helpOpen.set(true); }
  closeHelp() { this.helpOpen.set(false); }

  // ── Merge-Paare für Darstellung ───────────────────────────────────────────

  getMergedPairs(): Array<{ a: PlacedTable; b: PlacedTable }> {
    const tables = this.placedTables();
    const pairs: Array<{ a: PlacedTable; b: PlacedTable }> = [];
    const seen  = new Set<number>();
    for (const t of tables) {
      if (t.mergedWith !== undefined && !seen.has(t.id)) {
        const other = tables.find(o => o.id === t.mergedWith);
        if (other) { pairs.push({ a: t, b: other }); seen.add(t.id); seen.add(other.id); }
      }
    }
    return pairs;
  }

  getMergeLineStyle(a: PlacedTable, b: PlacedTable): Record<string, string> {
    const ca  = this.getTableCenter(a);
    const cb  = this.getTableCenter(b);
    const len = Math.hypot(cb.x - ca.x, cb.y - ca.y);
    const ang = Math.atan2(cb.y - ca.y, cb.x - ca.x) * 180 / Math.PI;
    return {
      left:            ca.x + 'px',
      top:             ca.y + 'px',
      width:           len + 'px',
      transform:       `rotate(${ang}deg)`,
      transformOrigin: '0 50%',
    };
  }

  getMidpointStyle(a: PlacedTable, b: PlacedTable): Record<string, string> {
    const ca = this.getTableCenter(a);
    const cb = this.getTableCenter(b);
    return {
      left: ((ca.x + cb.x) / 2) + 'px',
      top:  ((ca.y + cb.y) / 2) + 'px',
    };
  }

  // ── Wand ──────────────────────────────────────────────────────────────────

  onWallMouseDown(event: PointerEvent, id: number) {
    event.preventDefault(); event.stopPropagation();
    this.selectedWallId.set(id);
    this.selectedTableId.set(null);
    this.selectedDecorId.set(null);
    const wall = this.placedWalls().find(w => w.id === id)!;
    const w    = this.clientToWorld(event.clientX, event.clientY);
    this.activeDrag = { mode: 'move-wall', id,
      offsetX: w.x - wall.x,
      offsetY: w.y - wall.y };
  }

  onWallEndMouseDown(event: PointerEvent, id: number, end: 'left' | 'right') {
    event.preventDefault(); event.stopPropagation();
    const rect  = this.canvasRef.nativeElement.getBoundingClientRect();
    const wall  = this.placedWalls().find(w => w.id === id)!;
    const rad   = wall.rotation * Math.PI / 180;
    const axisX = Math.cos(rad), axisY = Math.sin(rad);
    const half  = wall.length / 2;
    const fixedX = end === 'right' ? wall.x - half * axisX : wall.x + half * axisX;
    const fixedY = end === 'right' ? wall.y - half * axisY : wall.y + half * axisY;
    this.activeDrag = { mode: 'wall-len', id, fixedX, fixedY, axisX, axisY };
  }

  removeWall(event: Event, id: number) {
    event.stopPropagation();
    this.placedWalls.update(ws => ws.filter(w => w.id !== id));
    this.selectedWallId.set(null);
    this.normalizeLayoutOrigin();
  }

  onRotateWallMouseDown(event: PointerEvent, id: number) {
    this.onRotateHandleMouseDown(event, id, 'wall');
  }

  // ── Dekor-Element ─────────────────────────────────────────────────────────

  onDecorMouseDown(event: PointerEvent, id: number) {
    event.preventDefault(); event.stopPropagation();
    this.selectedDecorId.set(id);
    this.selectedTableId.set(null);
    this.selectedWallId.set(null);
    this.editingSeatsId.set(null);
    const decor = this.placedDecors().find(d => d.id === id)!;
    const w     = this.clientToWorld(event.clientX, event.clientY);
    this.activeDrag = { mode: 'move-decor', id,
      offsetX: w.x - decor.x,
      offsetY: w.y - decor.y };
  }

  removeDecor(event: Event, id: number) {
    event.stopPropagation();
    this.placedDecors.update(ds => ds.filter(d => d.id !== id));
    this.selectedDecorId.set(null);
    this.normalizeLayoutOrigin();
  }

  // ── Label-Text bearbeiten ─────────────────────────────────────────────────

  onLabelDblClick(event: MouseEvent, id: number) {
    event.stopPropagation();
    this.editingLabelId.set(id);
    setTimeout(() => {
      const input = this.canvasRef.nativeElement.querySelector('.label-edit-input') as HTMLInputElement;
      input?.focus();
      input?.select();
    }, 0);
  }

  /**
   * Live-Update während des Tippens, damit sich die Textbox-Breite sofort an
   * die aktuelle Zeichenlänge anpasst (statt erst nach Enter/Blur). Speichert
   * noch nicht — das passiert erst über applyLabelText() beim Verlassen des
   * Editier-Modus.
   */
  onLabelInputChange(event: Event, id: number) {
    const value = (event.target as HTMLInputElement).value;
    this.placedDecors.update(ds => ds.map(d => d.id === id ? { ...d, text: value } : d));
  }

  onLabelInputKeydown(event: KeyboardEvent, id: number) {
    if (event.key === 'Enter') {
      this.applyLabelText(id, (event.target as HTMLInputElement).value);
    } else if (event.key === 'Escape') {
      this.editingLabelId.set(null);
    }
  }

  onLabelInputBlur(event: FocusEvent, id: number) {
    this.applyLabelText(id, (event.target as HTMLInputElement).value);
  }

  private applyLabelText(id: number, text: string) {
    this.placedDecors.update(ds => ds.map(d => d.id === id ? { ...d, text: text.trim() } : d));
    this.editingLabelId.set(null);
    this.autoSaveLayout();
  }

  // ── Globale Maus-Events ───────────────────────────────────────────────────

  @HostListener('document:pointermove', ['$event'])
  onMouseMove(event: PointerEvent) {
    // ── Maus-Pan auf freier Fläche (siehe onCanvasMouseDown) ──
    if (this.mousePan) {
      const mp = this.mousePan;
      if (!mp.moved && Math.hypot(event.clientX - mp.startX, event.clientY - mp.startY) < 4) return;
      mp.moved = true;
      this.panX.update(p => p + event.clientX - mp.lastX);
      this.panY.update(p => p + event.clientY - mp.lastY);
      mp.lastX = event.clientX;
      mp.lastY = event.clientY;
      return;
    }
    // ── Palette-Pointer: Element direkt beim Eintreten in den Canvas platzieren ──
    if (this.palettePointerType && !this.activeDrag && this.canvasRef) {
      const r = this.canvasRef.nativeElement.getBoundingClientRect();
      if (event.clientX >= r.left && event.clientX <= r.right &&
          event.clientY >= r.top  && event.clientY <= r.bottom) {
        const type = this.palettePointerType;
        this.palettePointerType = null;
        this.dragFromPalette    = null;
        const { x: wx, y: wy } = this.clientToWorld(event.clientX, event.clientY);
        const newId = (type === 'wall' || this.isDecorType(type)) ? this.nextId++ : this.nextTableId();

        if (type === 'wall') {
          this.placedWalls.update(ws => [...ws, { id: newId, x: wx, y: wy, length: 120, rotation: 0 }]);
          this.selectedWallId.set(newId);
          this.selectedTableId.set(null);
          this.selectedDecorId.set(null);
          this.activeDrag = { mode: 'move-wall', id: newId, offsetX: 0, offsetY: 0 };
        } else if (this.isDecorType(type)) {
          const { w, h } = this.getDecorSize(type);
          this.placedDecors.update(ds => [...ds, {
            id: newId, type, x: wx - w / 2, y: wy - h / 2, rotation: 0, scale: 1,
          }]);
          this.selectedDecorId.set(newId);
          this.selectedTableId.set(null);
          this.selectedWallId.set(null);
          this.activeDrag = { mode: 'move-decor', id: newId, offsetX: w / 2, offsetY: h / 2 };
        } else {
          const ttype = type as TableType;
          const { w, h } = this.getTableSize(ttype);
          this.placedTables.update(ts => [...ts, {
            id: newId, type: ttype,
            x: wx - w / 2, y: wy - h / 2,
            rotation: 0, scale: 1,
            seats: ttype === 'long' ? 6 : 4,
          }]);
          this.selectedTableId.set(newId);
          this.selectedWallId.set(null);
          this.selectedDecorId.set(null);
          this.activeDrag = { mode: 'move-table', id: newId, offsetX: w / 2, offsetY: h / 2 };
        }
      }
      return;
    }

    if (!this.activeDrag) return;
    const drag = this.activeDrag;
    const rect = this.canvasRef.nativeElement.getBoundingClientRect();
    const mx   = event.clientX - rect.left; // canvas-relativ (px)
    const my   = event.clientY - rect.top;
    const wx   = (mx - this.panX()) / this.zoom(); // Welt-Koordinaten
    const wy   = (my - this.panY()) / this.zoom();

    // Auto-Pan: wenn Drag-Modus und nah am Rand
    const isMoving = drag.mode === 'move-table' || drag.mode === 'move-wall' || drag.mode === 'move-decor';
    if (isMoving) {
      const THRESH = 80;
      const SPEED  = 6;
      const cw = rect.width;
      const ch = rect.height;
      this.autoPanVX = mx < THRESH ? SPEED : mx > cw - THRESH ? -SPEED : 0;
      this.autoPanVY = my < THRESH ? SPEED : my > ch - THRESH ? -SPEED : 0;
      if (this.autoPanVX !== 0 || this.autoPanVY !== 0) this.startAutoPan();
      else this.stopAutoPan();
    }

    switch (drag.mode) {
      case 'move-table':
        this.placedTables.update(ts => ts.map(t => t.id === drag.id
          ? { ...t, x: wx - drag.offsetX, y: wy - drag.offsetY } : t));
        break;

      case 'rotate': {
        const angle = Math.atan2(event.clientY - drag.cy, event.clientX - drag.cx);
        const delta = (angle - drag.startAngle) * (180 / Math.PI);
        if (drag.kind === 'table')
          this.placedTables.update(ts => ts.map(t => t.id === drag.id ? { ...t, rotation: drag.startRotation + delta } : t));
        else if (drag.kind === 'wall')
          this.placedWalls.update(ws => ws.map(w => w.id === drag.id ? { ...w, rotation: drag.startRotation + delta } : w));
        else
          this.placedDecors.update(ds => ds.map(d => d.id === drag.id ? { ...d, rotation: drag.startRotation + delta } : d));
        break;
      }

      case 'resize': {
        const dist     = Math.hypot(event.clientX - drag.cx, event.clientY - drag.cy);
        const newScale = Math.min(3, Math.max(0.4, drag.startScale * (dist / drag.startDist)));
        const z        = this.zoom();
        const px       = this.panX();
        const py       = this.panY();

        if (drag.kind === 'table') {
          const table    = this.placedTables().find(t => t.id === drag.id)!;
          const { w, h } = this.getTableSize(table.type);
          // cx/cy sind in client-Koordinaten → in Welt umrechnen
          const wcx = (drag.cx - rect.left - px) / z;
          const wcy = (drag.cy - rect.top  - py) / z;
          this.placedTables.update(ts => ts.map(t => t.id === drag.id
            ? { ...t, scale: newScale,
                x: wcx - (w * newScale) / 2,
                y: wcy - (h * newScale) / 2 } : t));
        } else {
          const decor    = this.placedDecors().find(d => d.id === drag.id)!;
          const { w, h } = this.getDecorSize(decor.type, decor.text);
          const wcx = (drag.cx - rect.left - px) / z;
          const wcy = (drag.cy - rect.top  - py) / z;
          this.placedDecors.update(ds => ds.map(d => d.id === drag.id
            ? { ...d, scale: newScale,
                x: wcx - (w * newScale) / 2,
                y: wcy - (h * newScale) / 2 } : d));
        }
        break;
      }

      case 'move-wall':
        this.placedWalls.update(ws => ws.map(w => w.id === drag.id
          ? { ...w, x: wx - drag.offsetX, y: wy - drag.offsetY } : w));
        break;

      case 'wall-len': {
        const proj = (wx - drag.fixedX) * drag.axisX + (wy - drag.fixedY) * drag.axisY;
        const len  = Math.max(40, proj);
        this.placedWalls.update(ws => ws.map(w => w.id === drag.id
          ? { ...w, length: len,
              x: drag.fixedX + (len / 2) * drag.axisX,
              y: drag.fixedY + (len / 2) * drag.axisY } : w));
        break;
      }

      case 'move-decor':
        this.placedDecors.update(ds => ds.map(d => d.id === drag.id
          ? { ...d, x: wx - drag.offsetX, y: wy - drag.offsetY } : d));
        break;
    }
  }

  @HostListener('document:pointerup')
  onMouseUp() {
    if (this.mousePan) {
      // Nicht gezogen → war ein normaler Klick auf freie Fläche
      const mp = this.mousePan;
      this.mousePan = null;
      if (!mp.moved && mp.tap) this.applyCanvasTap(mp.startX, mp.startY);
    }
    if (this.activeDrag?.mode === 'move-table') {
      this.checkMerge(this.activeDrag.id);
    }
    this.activeDrag = null;
    this.palettePointerType = null;
    this.stopAutoPan();
    this.normalizeLayoutOrigin();
  }

  /**
   * Elemente dürfen beim Verschieben mittlerweile auch über die obere/linke
   * Kante hinaus (ins Negative) gezogen werden. Andere Ansichten wie die
   * Raumübersicht verlassen sich aber standardmäßig auf natives Scrollen,
   * das keine negativen Positionen anzeigen kann — dort wäre so ein Element
   * unerreichbar. Deshalb wird der GESAMTE Raum nach jedem Drag so
   * verschoben, dass das oberste/linkeste Element wieder bei (0,0) beginnt;
   * die relative Anordnung aller Elemente zueinander bleibt dabei exakt
   * gleich, es verschiebt sich nur der gemeinsame Ursprung.
   *
   * Der Ursprung wird IMMER exakt auf (0,0) gesetzt (nicht nur bei negativen
   * Koordinaten korrigiert). Das ist wichtig, weil sonst nach dem Löschen
   * des bisher obersten/linkesten Elements ein Rest-Abstand oben/links
   * stehen bleiben würde, den niemand mehr "weggeschoben" hat.
   */
  private normalizeLayoutOrigin(): void {
    const xs: number[] = [];
    const ys: number[] = [];
    this.placedTables().forEach(t  => { xs.push(t.x); ys.push(t.y); });
    this.placedWalls().forEach(w   => { xs.push(w.x - w.length / 2); ys.push(w.y - 8); });
    this.placedDecors().forEach(d  => { xs.push(d.x); ys.push(d.y); });
    if (!xs.length) return;

    const minX = Math.min(...xs);
    const minY = Math.min(...ys);
    const dx = -minX;
    const dy = -minY;
    if (!dx && !dy) return;

    this.placedTables.update(ts => ts.map(t => ({ ...t, x: t.x + dx, y: t.y + dy })));
    this.placedWalls.update(ws  => ws.map(w => ({ ...w, x: w.x + dx, y: w.y + dy })));
    this.placedDecors.update(ds => ds.map(d => ({ ...d, x: d.x + dx, y: d.y + dy })));
  }
}
