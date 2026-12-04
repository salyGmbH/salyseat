import { Component, Input, OnChanges, SimpleChanges, inject, signal } from '@angular/core';
import { DatePipe } from '@angular/common';
import { MatIconModule } from '@angular/material/icon';
import {
  AUDIT_ACTION_LABELS, AuditChangeItem, AuditEntityType, AuditLogEntry, AuditLogService,
  auditActorLabel, auditChangeItems, auditChangeLines,
} from '../../services/audit-log.service';

/**
 * Zeigt den Audit-Trail eines Objekts: "Zuletzt: #03 Anna · storniert · 02.10. 14:32",
 * aufklappbar zum vollständigen Verlauf inkl. geänderter Felder.
 * Generisch über entityType/entityId — für weitere Objekte (Warteliste, Sperren …)
 * wiederverwendbar, sobald das Backend sie protokolliert.
 */
@Component({
  selector: 'app-audit-history',
  standalone: true,
  imports: [DatePipe, MatIconModule],
  templateUrl: './audit-history.component.html',
  styleUrl: './audit-history.component.scss',
})
export class AuditHistoryComponent implements OnChanges {
  private readonly audit = inject(AuditLogService);

  @Input({ required: true }) entityType!: AuditEntityType;
  /** Weglassen bei mandantenweiten Objekten (packages, opening_hours). */
  @Input() entityId?: string;
  /** Hochzählen, um nach dem Speichern neu zu laden (z. B. auf Einstellungsseiten). */
  @Input() reloadKey = 0;
  /**
   * 'compact' = einzeilig (Dialoge, Karten) · 'panel' = eigene Karte mit Avatar,
   * Badge und Timeline (Einstellungsseiten).
   */
  @Input() variant: 'compact' | 'panel' = 'compact';
  /**
   * Feed-Modus: statt eines einzelnen Objekts alle Einträge dieses Typs der
   * letzten N Tage (z. B. "Letzte Gutschein-Aktivität"). Jeder Eintrag zeigt dann
   * zusätzlich, um welches Objekt es geht (Gutschein-Code).
   */
  @Input() feedDays: number | null = null;
  /** Überschrift der Panel-Variante. */
  @Input() heading = 'Zuletzt geändert';
  /**
   * Nur Einträge mit Bezug auf diesen Zeitraum (YYYY-MM-DD) — z. B. die in der
   * Schichtplanung angezeigte Woche. Nicht der Zeitpunkt der Änderung.
   */
  @Input() subjectFrom: string | null = null;
  @Input() subjectTo: string | null = null;
  /** Panel direkt aufgeklappt anzeigen (z. B. nach Klick auf "Verlauf"). */
  @Input() startExpanded = false;
  /**
   * Panel-Variante: Text, wenn (noch) nichts protokolliert ist. Ohne Angabe
   * rendert die Komponente bei leerem Verlauf gar nichts.
   */
  @Input() emptyHint: string | null = null;

  readonly entries  = signal<AuditLogEntry[]>([]);
  readonly loading  = signal(false);
  readonly expanded = signal(false);

  ngOnChanges(changes: SimpleChanges): void {
    const isFeed = this.feedDays !== null;
    const tenantLevel = ['packages', 'opening_hours', 'shift_plan'].includes(this.entityType);
    if (!isFeed && !this.entityId && !tenantLevel) return;
    this.loading.set(true);
    // Beim Neuladen nach dem Speichern (nur reloadKey geändert) aufgeklappt lassen.
    if (!changes['reloadKey'] || changes['reloadKey'].firstChange) this.expanded.set(this.startExpanded);
    const subject = this.subjectFrom && this.subjectTo ? { from: this.subjectFrom, to: this.subjectTo } : undefined;
    const source$ = isFeed
      ? this.audit.feed(this.entityType, this.feedDays!)
      : this.audit.forEntity(this.entityType, this.entityId, subject);
    source$.subscribe(entries => {
      this.entries.set(entries);
      this.loading.set(false);
    });
  }

  actionLabel(action: string): string {
    return AUDIT_ACTION_LABELS[action] ?? action;
  }

  /** Mitarbeiter (per ID-Abfrage) bevorzugen, sonst eingeloggter User, sonst unbekannt (Altbestand). */
  actorLabel(e: AuditLogEntry): string {
    return auditActorLabel(e);
  }

  changeLines(e: AuditLogEntry): string[] {
    return auditChangeLines(e.changes);
  }

  /** Code wird als eigener Chip gezeigt (subject) — nicht nochmal als Änderungszeile. */
  changeItems(e: AuditLogEntry): AuditChangeItem[] {
    const { code: _code, ...rest } = e.changes ?? {};
    return auditChangeItems(e.changes ? rest : null);
  }

  /** Worum geht es? Aktuell der Gutschein-Code (bei "gelöscht" aus dem Vorher-Wert). */
  subject(e: AuditLogEntry): string | null {
    const c = e.changes?.['code'];
    const v = c ? (c.to ?? c.from) : null;
    return typeof v === 'string' && v !== '' ? v : null;
  }

  /** Im Feed die Objekt-Kennung zeigen; im Verlauf eines einzelnen Objekts ist sie redundant. */
  get showSubject(): boolean {
    return this.feedDays !== null;
  }

  /** Name ohne "#02 " — die Nummer wird in der Panel-Ansicht als eigener Chip gezeigt. */
  displayName(e: AuditLogEntry): string {
    if (e.employee_number !== null && e.staff_name) return e.staff_name;
    return e.user_label ?? 'Unbekannt';
  }

  staffNumber(e: AuditLogEntry): string | null {
    return e.employee_number !== null && e.staff_name ? '#' + String(e.employee_number).padStart(2, '0') : null;
  }

  initials(e: AuditLogEntry): string {
    const name = this.displayName(e).split('@')[0];
    const parts = name.split(/[\s._-]+/).filter(Boolean);
    return ((parts[0]?.[0] ?? '?') + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase();
  }

  /** Farbklasse je Aktion: anlegen grün, löschen/stornieren rot, sonst neutral. */
  actionKind(action: string): 'create' | 'danger' | 'neutral' {
    if (['created', 'special_closing_created', 'shift_created', 'shifts_week_copied',
         'shifts_template_applied', 'shifts_bulk', 'swap_accepted', 'plan_published'].includes(action)) return 'create';
    if (['deleted', 'cancelled', 'no_show', 'special_closing_deleted', 'shift_deleted', 'swap_rejected'].includes(action)) return 'danger';
    return 'neutral';
  }

  relativeTime(iso: string): string {
    const d    = new Date(iso);
    const now  = new Date();
    const mins = Math.floor((now.getTime() - d.getTime()) / 60_000);
    const pad  = (n: number) => String(n).padStart(2, '0');
    const time = `${pad(d.getHours())}:${pad(d.getMinutes())}`;
    if (mins < 1)  return 'gerade eben';
    if (mins < 60) return `vor ${mins} Min.`;
    const sameDay = (a: Date, b: Date) => a.toDateString() === b.toDateString();
    if (sameDay(d, now) && mins < 6 * 60) return `vor ${Math.floor(mins / 60)} Std.`;
    if (sameDay(d, now)) return `heute, ${time}`;
    const yesterday = new Date(now); yesterday.setDate(now.getDate() - 1);
    if (sameDay(d, yesterday)) return `gestern, ${time}`;
    return `${pad(d.getDate())}.${pad(d.getMonth() + 1)}.${d.getFullYear()}, ${time}`;
  }
}
