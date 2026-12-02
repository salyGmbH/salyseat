import { Component, EventEmitter, HostListener, Input, OnChanges, Output, computed, inject, signal } from '@angular/core';
import { DatePipe } from '@angular/common';
import { MatIconModule } from '@angular/material/icon';
import {
  AUDIT_ACTION_LABELS, AuditLogService, DayAuditEntry, auditActorLabel, auditChangeLines,
} from '../../services/audit-log.service';

/**
 * "Änderungen"-Modal im Raumplan: wer hat an den Reservierungen des gewählten
 * Tags (in diesem Raum) wann was gemacht. Bezug ist der Reservierungstag —
 * eine heute angelegte Buchung für Samstag erscheint also am Samstag.
 * Lädt bei jedem Öffnen neu (kein Polling, die Liste ist eine Momentaufnahme).
 */
@Component({
  selector: 'app-day-changes-modal',
  standalone: true,
  imports: [DatePipe, MatIconModule],
  templateUrl: './day-changes-modal.component.html',
  styleUrl: './day-changes-modal.component.scss',
})
export class DayChangesModalComponent implements OnChanges {
  private readonly audit = inject(AuditLogService);

  @Input() open = false;
  @Input({ required: true }) venueId!: string;
  @Input() venueName = '';
  /** YYYY-MM-DD */
  @Input({ required: true }) date!: string;
  /** Interne Tisch-ID → angezeigte Tischnummer (wie im Raumplan). */
  @Input() tableLabel: (id: number) => string = id => String(id);

  @Output() closed = new EventEmitter<void>();

  readonly entries     = signal<DayAuditEntry[]>([]);
  readonly loading     = signal(false);
  readonly error       = signal<string | null>(null);
  /** Filter: null = alle, sonst Actor-Label ("#02 Lena Vogel" bzw. Login-Konto). */
  readonly actorFilter = signal<string | null>(null);

  readonly actors = computed(() => {
    const counts = new Map<string, number>();
    for (const e of this.entries()) {
      const a = auditActorLabel(e);
      counts.set(a, (counts.get(a) ?? 0) + 1);
    }
    return [...counts.entries()]
      .map(([label, count]) => ({ label, count }))
      .sort((a, b) => a.label.localeCompare(b.label, 'de'));
  });

  readonly filtered = computed(() => {
    const f = this.actorFilter();
    return f === null ? this.entries() : this.entries().filter(e => auditActorLabel(e) === f);
  });

  ngOnChanges(): void {
    if (this.open && this.venueId && this.date) this.load();
  }

  @HostListener('document:keydown.escape')
  onEsc(): void {
    if (this.open) this.close();
  }

  close(): void {
    this.closed.emit();
  }

  private load(): void {
    this.loading.set(true);
    this.error.set(null);
    this.actorFilter.set(null);
    this.audit.forVenueDay(this.venueId, this.date).subscribe({
      next: entries => {
        this.entries.set(entries);
        this.loading.set(false);
      },
      error: () => {
        this.entries.set([]);
        this.error.set('Änderungen konnten nicht geladen werden.');
        this.loading.set(false);
      },
    });
  }

  dateLabel(): string {
    const [y, m, d] = this.date.split('-');
    return `${d}.${m}.${y}`;
  }

  actorLabel(e: DayAuditEntry): string {
    return auditActorLabel(e);
  }

  actionLabel(action: string): string {
    return AUDIT_ACTION_LABELS[action] ?? action;
  }

  /** Farbklasse je Aktion — Storno/No-Show rot, Anlegen grün, Rest neutral. */
  actionKind(action: string): 'create' | 'danger' | 'neutral' {
    if (action === 'created') return 'create';
    if (action === 'cancelled' || action === 'no_show') return 'danger';
    return 'neutral';
  }

  guestLabel(e: DayAuditEntry): string {
    const r = e.reservation;
    return r.guest_first_name ? `${r.guest_first_name} ${r.guest_name}` : r.guest_name;
  }

  tablesLabel(e: DayAuditEntry): string {
    const ids = e.reservation.table_ids;
    if (!ids.length) return 'ohne Tisch';
    return (ids.length > 1 ? 'Tische ' : 'Tisch ') + ids.map(id => '#' + this.tableLabel(id)).join(' + ');
  }

  changeLines(e: DayAuditEntry): string[] {
    return auditChangeLines(e.changes, this.tableLabel);
  }
}
