import { Component, OnInit, computed, inject, signal } from '@angular/core';
import { MatIconModule } from '@angular/material/icon';
import { FormsModule } from '@angular/forms';
import { TranslateModule } from '@ngx-translate/core';
import { forkJoin, of, Observable } from 'rxjs';
import { catchError, tap } from 'rxjs/operators';
import { ReservationsService } from '../../../services/reservations.service';
import { RoomsService } from '../../../services/rooms.service';
import { Reservation, ReservationStatus, STATUS_LABELS } from '../../../services/reservation.types';
import { StatusColorsService, StatusKey } from '../../../services/status-colors.service';
import { StatusIconComponent } from '../../../shared/status-icon/status-icon.component';
import { OpenDatePickerDirective } from '../../../shared/directives/open-date-picker.directive';
import jsPDF from 'jspdf';
import autoTable from 'jspdf-autotable';

@Component({
  selector: 'app-reservierungsliste',
  standalone: true,
  imports: [MatIconModule, FormsModule, TranslateModule, StatusIconComponent, OpenDatePickerDirective],
  templateUrl: './reservierungsliste.component.html',
  styleUrl: './reservierungsliste.component.scss',
})
export class ReservierungslisteComponent implements OnInit {

  readonly infoOpen = signal(false);

  private readonly svc          = inject(ReservationsService);
  private readonly statusColors = inject(StatusColorsService);
  private readonly roomsService = inject(RoomsService);

  readonly reservations = this.svc.reservations;
  readonly total        = this.svc.total;
  readonly loading      = this.svc.loading;
  readonly viewMode     = this.statusColors.viewMode;

  /** true wenn eine echte E-Mail hinterlegt ist (kein …@noemail.local-Backend-Platzhalter) */
  isRealEmail(email: string | null | undefined): boolean {
    return !!email && !email.endsWith('@noemail.local');
  }

  /** Räume die in den geladenen Reservierungen vorkommen (dynamisch) */
  readonly availableRooms = computed(() => {
    const seen = new Map<string, string>();
    for (const r of this.svc.reservations()) {
      if (!seen.has(r.venue_id)) seen.set(r.venue_id, r.venue_name);
    }
    return Array.from(seen.entries()).map(([id, name]) => ({ id, name }));
  });

  /** Feste Tag-Optionen — immer sichtbar */
  private readonly predefinedTags = ['Mit Hund', 'Rollstuhl', 'Geburtstag', 'Hochzeit'];

  /** Feste Tags + alle weiteren die dynamisch in den Reservierungen vorkommen */
  readonly availableTags = computed(() => {
    const extra = new Set<string>();
    for (const r of this.svc.reservations()) {
      r.guest_gasttypen?.forEach(t => { if (!this.predefinedTags.includes(t)) extra.add(t); });
      r.guest_hinweise?.forEach(t => { if (!this.predefinedTags.includes(t)) extra.add(t); });
    }
    return [
      ...this.predefinedTags,
      ...Array.from(extra).sort((a, b) => a.localeCompare(b, 'de')),
    ];
  });

  private readonly bookingStatusToKey: Record<ReservationStatus, StatusKey> = {
    pending:   'waiting',
    confirmed: 'confirmed',
    seated:    'active',
    cleanup:   'cleanup',
    completed: 'completed',
    cancelled: 'cancelled',
    no_show:   'no_show',
  };

  colorForBooking(s: ReservationStatus): string { return this.statusColors.colorFor(this.bookingStatusToKey[s]); }
  iconForBooking(s:  ReservationStatus): string { return this.statusColors.iconFor(this.bookingStatusToKey[s]);  }
  labelForBooking(s: ReservationStatus): string { return this.statusColors.labelFor(this.bookingStatusToKey[s]); }

  textColorFor(hex: string): string {
    if (!hex || !hex.startsWith('#')) return '#f0f0f0';
    const c = hex.substring(1);
    const rgb = parseInt(c.length === 3 ? c.split('').map(x => x + x).join('') : c, 16);
    const r = (rgb >> 16) & 0xff;
    const g = (rgb >>  8) & 0xff;
    const b =  rgb        & 0xff;
    return (r * 299 + g * 587 + b * 114) / 1000 > 150 ? '#000' : '#f0f0f0';
  }

  // ── Filter ────────────────────────────────────────────────────────────
  filterFrom      = '';
  filterTo        = '';   // leer = nur filterFrom als Einzeltag
  activeStatuses: string[] = [];
  activeVenues:   string[] = [];
  activeTags:     string[] = [];
  filterWithNote  = false;
  sortBy:         'time' | 'alpha' | 'table' = 'time';
  actionError     = signal<string | null>(null);

  readonly sortOptions: { value: 'time' | 'alpha' | 'table'; label: string; icon: string }[] = [
    { value: 'time',  label: 'reservierungsliste.sort_time',  icon: 'schedule'         },
    { value: 'alpha', label: 'reservierungsliste.sort_alpha', icon: 'sort_by_alpha'    },
    { value: 'table', label: 'reservierungsliste.sort_table', icon: 'table_restaurant' },
  ];

  readonly statusOptions = [
    { value: 'pending',   label: 'reservierungsliste.status_pending'   },
    { value: 'confirmed', label: 'reservierungsliste.status_confirmed' },
    { value: 'seated',    label: 'reservierungsliste.status_active'    },
    { value: 'completed', label: 'reservierungsliste.status_completed' },
    { value: 'cancelled', label: 'reservierungsliste.status_cancelled' },
    { value: 'no_show',   label: 'reservierungsliste.status_no_show'   },
  ];

  toggleStatusFilter(value: string): void {
    this.activeStatuses = this.activeStatuses.includes(value)
      ? this.activeStatuses.filter(s => s !== value)
      : [...this.activeStatuses, value];
  }

  toggleVenueFilter(id: string): void {
    this.activeVenues = this.activeVenues.includes(id)
      ? this.activeVenues.filter(v => v !== id)
      : [...this.activeVenues, id];
  }

  toggleTagFilter(tag: string): void {
    this.activeTags = this.activeTags.includes(tag)
      ? this.activeTags.filter(t => t !== tag)
      : [...this.activeTags, tag];
  }

  // ── Export (direkt aus aktiven Filtern) ───────────────────────────────
  printReservations: Reservation[] = [];

  dateLabel(): string {
    if (!this.filterTo || this.filterFrom === this.filterTo) return this.filterFrom;
    return `${this.filterFrom} – ${this.filterTo}`;
  }

  startExport(mode: 'print' | 'pdf'): void {
    const data = this.filteredReservations;
    if (mode === 'print') {
      this.printReservations = data;
      setTimeout(() => { window.print(); this.printReservations = []; }, 120);
    } else {
      this.downloadPdf(data);
    }
  }

  /**
   * PDF = Tagesliste für Service/Küche. Enthält genau die gefilterten Einträge
   * (Filter/Sortierung wie auf der Seite — hier nichts zusätzlich filtern).
   * Bewusst OHNE E-Mail: die Liste liegt ausgedruckt offen am Pass, für
   * Rückfragen reicht das Telefon. Stornierte/No-Shows bleiben drin (wer nur
   * die sehen will, filtert danach), werden aber grau gesetzt.
   *
   * Schrift ist die jsPDF-Standardschrift (WinAnsi): Zeichen wie ●/⚠ fehlen
   * dort — der Status-Punkt wird deshalb gezeichnet, nicht als Text gesetzt.
   */
  private downloadPdf(data: Reservation[]): void {
    const doc   = new jsPDF({ orientation: 'landscape', unit: 'mm', format: 'a4' });
    const pageW = doc.internal.pageSize.getWidth();
    const pageH = doc.internal.pageSize.getHeight();
    const left  = 12;
    const right = pageW - 12;

    const inactive = (r: Reservation) => r.status === 'cancelled' || r.status === 'no_show';
    const active   = data.filter(r => !inactive(r));
    const guests   = active.reduce((sum, r) => sum + (r.party_size ?? 0), 0);
    const multiDay = new Set(data.map(r => r.starts_at.substring(0, 10))).size > 1;
    const multiRoom = new Set(data.map(r => r.venue_id)).size > 1;

    // ── Kopf ──
    doc.setFont('helvetica', 'bold');
    doc.setFontSize(18);
    doc.setTextColor(25, 25, 25);
    doc.text('Reservierungen', left, 17);

    doc.setFontSize(12);
    doc.text(this.pdfDateLabel(), right, 17, { align: 'right' });

    doc.setFont('helvetica', 'normal');
    doc.setFontSize(9.5);
    doc.setTextColor(70, 70, 70);
    const summary = [
      `${active.length} ${active.length === 1 ? 'Reservierung' : 'Reservierungen'}`,
      `${guests} ${guests === 1 ? 'Person' : 'Personen'} erwartet`,
    ];
    const off = data.length - active.length;
    if (off > 0) summary.push(`${off} storniert / No-Show`);
    doc.text(summary.join('   ·   '), left, 24);

    doc.setTextColor(120, 120, 120);
    doc.text(this.pdfFilterLabel(), right, 24, { align: 'right' });

    doc.setDrawColor(200, 200, 200);
    doc.setLineWidth(0.3);
    doc.line(left, 27.5, right, 27.5);

    // ── Tabelle ──
    type Cell = string | { content: string; colSpan?: number; styles?: Record<string, unknown> };
    const body: Cell[][] = [];
    const rowRes: (Reservation | null)[] = [];   // Zeilenindex → Reservierung (null = Tages-Zwischenzeile)
    let lastDay = '';

    for (const r of data) {
      const day = r.starts_at.substring(0, 10);
      if (multiDay && day !== lastDay) {
        lastDay = day;
        const ofDay = data.filter(x => x.starts_at.startsWith(day) && !inactive(x));
        const dayGuests = ofDay.reduce((sum, x) => sum + (x.party_size ?? 0), 0);
        body.push([{
          content: `${this.formatDate(r.starts_at)}   ·   ${ofDay.length} Res.   ·   ${dayGuests} Pers.`,
          colSpan: 7,
          styles: { fontStyle: 'bold', fillColor: [236, 239, 243], textColor: [40, 40, 40], fontSize: 9.5 },
        }]);
        rowRes.push(null);
      }

      const name   = r.guest_first_name ? `${r.guest_first_name} ${r.guest_name}` : r.guest_name;
      const flags: string[] = [];
      if (r.guest_blocked) flags.push('Gesperrt');
      if (r.guest_no_show_count > 0) flags.push(`! ${r.guest_no_show_count}x No-Show`);

      const table = this.getTableDisplay(r);
      const tableCell = [table ? `Tisch ${table}` : '—', multiRoom ? r.venue_name : ''].filter(Boolean).join('\n');

      const persCell = r.kinder_stuehle ? `${r.party_size}\n+${r.kinder_stuehle} KS` : String(r.party_size);

      body.push([
        `${this.formatTime(r.starts_at)} – ${this.formatTime(r.ends_at)}`,
        tableCell,
        flags.length ? `${name}\n${flags.join(' · ')}` : name,
        persCell,
        r.guest_phone || '—',
        this.labelForBooking(r.status),
        this.pdfNotes(r),
      ]);
      rowRes.push(r);
    }

    autoTable(doc, {
      startY: 31,
      margin: { left, right: 12, bottom: 16 },
      head: [['Zeit', 'Tisch', 'Gast', 'Pers.', 'Telefon', 'Status', 'Hinweise & Notizen']],
      body: body as any,
      theme: 'plain',
      styles: { fontSize: 9, cellPadding: { top: 2.6, bottom: 2.6, left: 2.5, right: 2.5 }, textColor: [35, 35, 35], valign: 'top', overflow: 'linebreak' },
      headStyles: { fontStyle: 'bold', fontSize: 8, textColor: [110, 110, 110], fillColor: [255, 255, 255] },
      columnStyles: {
        0: { cellWidth: 25, fontStyle: 'bold' },
        1: { cellWidth: 26 },
        2: { cellWidth: 48 },
        3: { cellWidth: 14, halign: 'center', fontStyle: 'bold', fontSize: 10.5 },
        4: { cellWidth: 30 },
        5: { cellWidth: 30, cellPadding: { top: 2.6, bottom: 2.6, left: 6, right: 2.5 } },
        6: { cellWidth: 'auto' },
      },
      didParseCell: hook => {
        if (hook.section !== 'body') return;
        const r = rowRes[hook.row.index];
        if (!r) return;
        // Stornierte/No-Shows grau — bleiben lesbar, fallen aber nicht ins Auge
        if (inactive(r)) {
          hook.cell.styles.textColor = [160, 160, 160];
          if (hook.column.index !== 6) hook.cell.styles.fontStyle = 'italic';
        }
        // Zweite Zeile in Gast (Warnung) ist Teil desselben Textes — No-Show-Gäste
        // farblich markieren, damit der Hinweis beim Überfliegen auffällt.
        if (hook.column.index === 2 && !inactive(r) && (r.guest_blocked || r.guest_no_show_count > 0)) {
          hook.cell.styles.textColor = [180, 60, 30];
        }
      },
      didDrawCell: hook => {
        // Feine Trennlinie unter jeder Zeile (statt Zebrastreifen — ruhiger im Druck)
        if (hook.section === 'body' && hook.column.index === 0) {
          doc.setDrawColor(228, 228, 228);
          doc.setLineWidth(0.2);
          doc.line(left, hook.cell.y + hook.cell.height, right, hook.cell.y + hook.cell.height);
        }
        if (hook.section === 'head' && hook.column.index === 0) {
          doc.setDrawColor(190, 190, 190);
          doc.setLineWidth(0.3);
          doc.line(left, hook.cell.y + hook.cell.height, right, hook.cell.y + hook.cell.height);
        }
        // Status-Punkt in der Tenant-Statusfarbe
        if (hook.section === 'body' && hook.column.index === 5) {
          const r = rowRes[hook.row.index];
          if (!r) return;
          const [cr, cg, cb] = this.hexToRgb(this.colorForBooking(r.status));
          doc.setFillColor(cr, cg, cb);
          doc.circle(hook.cell.x + 3.2, hook.cell.y + 4.4, 1.3, 'F');
        }
      },
    });

    // ── Fußzeile auf jeder Seite ──
    const now   = new Date();
    const stamp = `Erstellt am ${now.toLocaleDateString('de-DE')}, ${now.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' })} Uhr`;
    const pages = doc.getNumberOfPages();
    for (let i = 1; i <= pages; i++) {
      doc.setPage(i);
      doc.setFont('helvetica', 'normal');
      doc.setFontSize(7.5);
      doc.setTextColor(140, 140, 140);
      doc.text(`${stamp}   ·   Enthält personenbezogene Daten – nach Gebrauch vernichten`, left, pageH - 8);
      doc.text(`Seite ${i} / ${pages}`, right, pageH - 8, { align: 'right' });
    }

    const filename = `Reservierungen_${this.dateLabel().replace(/\s/g, '')}.pdf`;
    doc.save(filename);
  }

  /** Alles, was Service/Küche wissen müssen — eine Angabe pro Zeile. */
  private pdfNotes(r: Reservation): string {
    const lines: string[] = [];
    const tags = [...(r.guest_hinweise ?? []), ...(r.guest_gasttypen ?? [])];
    if (tags.length)             lines.push(tags.join(' · '));
    if (r.occasion)              lines.push(`Anlass: ${r.occasion}`);
    if (r.packages?.length)      lines.push(`Packages: ${this.packageSummary(r).replace(/×/g, 'x')}`);
    if (r.preorder_items?.length) {
      lines.push(`Vorbestellt: ${r.preorder_items.map(p => `${p.quantity}x ${p.dish_name}`).join(', ')}`);
    }
    if (r.guest_notes?.trim())   lines.push(`Gast: ${r.guest_notes.trim()}`);
    if (r.admin_notes?.trim())   lines.push(`Intern: ${r.admin_notes.trim()}`);
    if (r.guest_internal_notes?.trim()) lines.push(`Gastprofil: ${r.guest_internal_notes.trim()}`);
    return lines.join('\n');
  }

  private pdfDateLabel(): string {
    const fmt = (iso: string) => this.formatDate(`${iso}T00:00`);
    if (!this.filterTo || this.filterFrom === this.filterTo) return fmt(this.filterFrom);
    return `${fmt(this.filterFrom)} – ${fmt(this.filterTo)}`;
  }

  /** Aktive Filter, damit eine gefilterte Liste nicht für vollständig gehalten wird. */
  private pdfFilterLabel(): string {
    const parts: string[] = [];
    if (this.activeVenues.length) {
      const names = this.availableRooms().filter(v => this.activeVenues.includes(v.id)).map(v => v.name);
      parts.push(`Raum: ${names.join(', ')}`);
    }
    if (this.activeStatuses.length) {
      parts.push(`Status: ${this.activeStatuses.map(s => this.statusLabel(s)).join(', ')}`);
    }
    if (this.activeTags.length) parts.push(`Merkmale: ${this.activeTags.join(', ')}`);
    if (this.filterWithNote)    parts.push('nur mit Notiz');
    return parts.length ? `Filter – ${parts.join('  ·  ')}` : 'Alle Räume und Status';
  }

  private hexToRgb(hex: string): [number, number, number] {
    let c = (hex ?? '').trim().replace('#', '');
    if (c.length === 3) c = c.split('').map(x => x + x).join('');
    if (!/^[0-9a-f]{6}$/i.test(c)) return [107, 114, 128];
    const n = parseInt(c, 16);
    return [(n >> 16) & 0xff, (n >> 8) & 0xff, n & 0xff];
  }

  // ── Laden ──────────────────────────────────────────────────────────────
  ngOnInit(): void {
    this.filterFrom = this.getToday();
    this.filterTo   = '';   // kein Enddatum → Einzeltag
    this.load();
  }

  private getToday(): string {
    const d = new Date();
    return new Date(d.getTime() - d.getTimezoneOffset() * 60000)
      .toISOString().split('T')[0];
  }

  /** Venue-ids, deren Tischplan bereits nachgeladen wurde (Cache gegen Mehrfach-Requests). */
  private readonly loadedRoomLayoutIds = new Set<string>();

  load(): void {
    this.actionError.set(null);
    const hasRange = this.filterFrom && this.filterTo;
    this.svc.load({
      date:     !hasRange && this.filterFrom ? this.filterFrom : undefined,
      dateFrom: hasRange ? this.filterFrom : undefined,
      dateTo:   hasRange ? this.filterTo   : undefined,
    }).subscribe(res => {
      // Tischpläne der betroffenen Räume nachladen, damit statt der rohen
      // technischen Tisch-id die vom Betreiber vergebene Anzeigenummer
      // (displayNumber) angezeigt werden kann (siehe getTableDisplay()).
      const venueIds = [...new Set(
        res.reservations.filter(r => r.table_number != null).map(r => r.venue_id),
      )];
      this.ensureRoomLayouts(venueIds).subscribe();
    });
  }

  /** Lädt den Tischplan jedes noch nicht gecachten Raums nach (parallel). */
  private ensureRoomLayouts(venueIds: string[]): Observable<unknown> {
    const toLoad = venueIds.filter(id => !this.loadedRoomLayoutIds.has(id));
    if (toLoad.length === 0) return of(null);
    return forkJoin(
      toLoad.map(id =>
        this.roomsService.loadRoomLayout(id).pipe(
          tap(() => this.loadedRoomLayoutIds.add(id)),
          catchError(() => of(null)),
        ),
      ),
    );
  }

  /**
   * Anzeigenummer für den Tisch einer Reservierung — löst `table_number`
   * (rohe technische id) über den (ggf. nachgeladenen) Tischplan des
   * jeweiligen Raums zur vom Betreiber vergebenen Nummer auf. Fallback: die
   * rohe id, solange der Tischplan noch lädt oder keine eigene Nummer gesetzt
   * ist.
   */
  getTableDisplay(r: Reservation): string {
    if (r.table_number === null || r.table_number === undefined) return '';
    const table = this.roomsService.getRoom(r.venue_id)?.tables?.find(t => t.id === r.table_number);
    const custom = table?.displayNumber?.trim();
    return custom ? custom : String(r.table_number);
  }

  /** Reservierungen gefiltert (Status + Raum) und sortiert */
  get filteredReservations(): Reservation[] {
    let list = this.svc.reservations();

    if (this.activeStatuses.length) {
      list = list.filter(r => this.activeStatuses.includes(r.status));
    }
    if (this.activeVenues.length) {
      list = list.filter(r => this.activeVenues.includes(r.venue_id));
    }
    if (this.activeTags.length) {
      list = list.filter(r =>
        this.activeTags.every(tag =>
          r.guest_gasttypen?.includes(tag) || r.guest_hinweise?.includes(tag)
        )
      );
    }
    if (this.filterWithNote) {
      list = list.filter(r => r.guest_notes && r.guest_notes.trim().length > 0);
    }

    switch (this.sortBy) {
      case 'alpha':
        return [...list].sort((a, b) => a.guest_name.localeCompare(b.guest_name, 'de'));
      case 'table':
        return [...list].sort((a, b) => (a.table_number ?? 9999) - (b.table_number ?? 9999));
      default: // 'time'
        // Direkter String-Vergleich statt new Date().getTime() — starts_at ist
        // ein konsistent formatierter ISO-String, der lexikografisch bereits
        // chronologisch sortiert (siehe formatDate()/formatTime() oben zur
        // Begründung, warum new Date() hier vermieden wird).
        return [...list].sort((a, b) => a.starts_at.localeCompare(b.starts_at));
    }
  }

  resetToToday(): void {
    this.filterFrom      = this.getToday();
    this.filterTo        = '';
    this.activeStatuses  = [];
    this.activeVenues    = [];
    this.activeTags      = [];
    this.filterWithNote  = false;
    this.sortBy          = 'time';
    this.load();
  }

  // ── Helpers ────────────────────────────────────────────────────────────
  statusLabel(s: string): string {
    return STATUS_LABELS[s as ReservationStatus] ?? s;
  }

  /**
   * WICHTIG: NICHT `new Date(iso).toLocaleDateString()/toLocaleTimeString()`
   * verwenden — das Backend liefert `starts_at` zwar mit UTC-Offset-Suffix
   * (`\DateTimeInterface::ATOM`), der numerische Wert ist aber die
   * tatsächliche lokale Uhrzeit des Venues, keine echte UTC-Zeit. `new Date()`
   * würde diesen Wert daher fälschlich als UTC interpretieren und beim
   * Anzeigen in die Zeitzone des BROWSERS/Geräts konvertieren — bei einer
   * abweichenden Geräte-Zeitzone (z. B. unterwegs) verschieben sich die
   * angezeigten Uhrzeiten dann um mehrere Stunden und passen nicht mehr zu
   * den Öffnungszeiten. Stattdessen wird Datum/Uhrzeit direkt aus dem
   * ISO-String geschnitten — exakt wie in floor-reservations.service.ts /
   * raum-detail.component.ts.
   */
  formatDate(iso: string): string {
    return this.toLocalComponentsDate(iso).toLocaleDateString('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit', year: 'numeric' });
  }

  formatTime(iso: string): string {
    return iso.substring(11, 16);
  }

  /**
   * Baut ein Date-Objekt NUR aus den lokalen Y/M/D/H/m-Komponenten des
   * ISO-Strings auf (Date-Konstruktor mit einzelnen Zahlen, nicht der
   * ISO-String-Konstruktor) — dadurch liest `toLocaleDateString()` exakt
   * dieselben Komponenten wieder aus, unabhängig von der Zeitzone des
   * Geräts. Nur für formatierte Datumsanzeige (Wochentag etc.) nötig; die
   * Uhrzeit wird oben direkt per substring() ausgegeben.
   */
  private toLocalComponentsDate(iso: string): Date {
    const y  = Number(iso.substring(0, 4));
    const mo = Number(iso.substring(5, 7));
    const d  = Number(iso.substring(8, 10));
    return new Date(y, mo - 1, d);
  }

  /** "2× Bday Feier, 1× Aperitif" — für Anzeige in der Reservierungsliste. */
  packageSummary(r: Reservation): string {
    return (r.packages ?? [])
      .map(p => `${p.quantity}× ${p.package_name}`)
      .join(', ');
  }
}
