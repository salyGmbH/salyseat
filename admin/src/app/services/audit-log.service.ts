import { Injectable, inject } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable, catchError, map, of } from 'rxjs';

/** packages / opening_hours sind mandantenweit — ohne entity_id abfragbar. */
export type AuditEntityType = 'reservation' | 'voucher' | 'packages' | 'opening_hours' | 'shift_plan';

export const AUDIT_ACTION_LABELS: Record<string, string> = {
  created:         'angelegt',
  updated:         'bearbeitet',
  confirmed:       'bestätigt',
  seated:          'eingecheckt',
  cleanup_started: 'ausgecheckt (Reinigung)',
  completed:       'abgeschlossen',
  reopened:        'wieder geöffnet',
  cancelled:       'storniert',
  no_show:         'als No-Show markiert',
  payment_captured: 'Anzahlung eingezogen',
  payment_released: 'Anzahlung freigegeben',
  redeemed:        'eingelöst',
  deleted:         'gelöscht',
  special_closing_created: 'Sondertag angelegt',
  special_closing_deleted: 'Sondertag gelöscht',
  shift_created:           'Schicht angelegt',
  shift_updated:           'Schicht geändert',
  shift_deleted:           'Schicht gelöscht',
  shift_reassigned:        'Schicht umbesetzt',
  shift_moved:             'Schicht verschoben',
  plan_published:          'Plan veröffentlicht',
  shifts_week_copied:      'Vorwoche kopiert',
  shifts_template_applied: 'Vorlage angewendet',
  shifts_bulk:             'Schichten angelegt',
  swap_accepted:           'Tausch angenommen',
  swap_rejected:           'Tausch abgelehnt',
};

/** "#02 Lena Vogel" bzw. Login-Konto, wenn keine Mitarbeiter-ID angegeben wurde. */
export function auditActorLabel(e: { employee_number: number | null; staff_name: string | null; user_label: string | null }): string {
  if (e.employee_number !== null && e.staff_name) {
    return `#${String(e.employee_number).padStart(2, '0')} ${e.staff_name}`;
  }
  return e.user_label ?? 'Unbekannt';
}

const FIELD_LABELS: Record<string, string> = {
  guest_name:       'Name',
  guest_first_name: 'Vorname',
  guest_phone:      'Telefon',
  party_size:       'Personen',
  kinder_stuehle:   'Kinderstühle',
  starts_at:        'Zeit',
  duration_minutes: 'Dauer (Min.)',
  tables:           'Tisch',
  venue:            'Raum',
  occasion:         'Anlass',
  notes:            'Notiz',
  code:             'Code',
  amount:           'Betrag',
  redeemed:         'Eingelöst',
  remaining:        'Restbetrag',
  packages_added:   'Neu',
  packages_removed: 'Entfernt',
  packages_changed: 'Geändert',
  weekday_0:        'Montag',
  weekday_1:        'Dienstag',
  weekday_2:        'Mittwoch',
  weekday_3:        'Donnerstag',
  weekday_4:        'Freitag',
  weekday_5:        'Samstag',
  weekday_6:        'Sonntag',
  period:           'Zeitraum',
  hours:            'Zeiten',
  reason:           'Grund',
  shift:            'Schicht',
  count:            'Anzahl',
  swap:             'Tausch',
  week:             'Woche',
  notified:         'Per Mail benachrichtigt',
};

const MONEY_FIELDS = new Set(['amount', 'redeemed', 'remaining']);

export interface AuditChangeItem {
  label: string;
  text: string;
  /** 'add' | 'remove' | 'change' — für farbliche Markierung in der Panel-Ansicht. */
  kind: 'add' | 'remove' | 'change';
}

/**
 * Wie auditChangeLines(), aber strukturiert: Listen-Felder (packages_added/…)
 * werden in einzelne Einträge aufgeteilt, damit jedes Package eine eigene Zeile bekommt.
 */
export function auditChangeItems(
  changes: Record<string, { from: unknown; to: unknown }> | null,
  tableLabel: (id: number) => string = id => String(id),
): AuditChangeItem[] {
  if (!changes) return [];
  const items: AuditChangeItem[] = [];
  for (const [field, c] of Object.entries(changes)) {
    if (field === 'status') continue;
    const kind: AuditChangeItem['kind'] =
      c.from === null || c.from === undefined ? 'add'
      : c.to === null || c.to === undefined   ? 'remove'
      : 'change';
    const list = kind === 'remove' ? c.from : c.to;
    if (field.startsWith('packages_') && Array.isArray(list)) {
      const k: AuditChangeItem['kind'] = field === 'packages_added' ? 'add' : field === 'packages_removed' ? 'remove' : 'change';
      for (const entry of list) items.push({ label: FIELD_LABELS[field] ?? field, text: String(entry), kind: k });
      continue;
    }
    const line = auditChangeLines({ [field]: c }, tableLabel)[0];
    const label = FIELD_LABELS[field] ?? field;
    items.push({ label, text: line.slice(label.length + 2), kind });
  }
  return items;
}

/**
 * Feldänderungen lesbar machen: "Tisch: #4 → #7", "Zeit: 01.10. 19:00 → 19:30".
 * `tableLabel` übersetzt interne Tisch-IDs in die angezeigte Tischnummer (Raumplan);
 * ohne Übersetzer wird die ID angezeigt.
 */
export function auditChangeLines(
  changes: Record<string, { from: unknown; to: unknown }> | null,
  tableLabel: (id: number) => string = id => String(id),
): string[] {
  if (!changes) return [];
  const fmt = (field: string, v: unknown): string => {
    if (v === null || v === undefined || v === '' || (Array.isArray(v) && v.length === 0)) return '—';
    if (field === 'tables' && Array.isArray(v)) return v.map(id => '#' + tableLabel(Number(id))).join(' + ');
    if (field === 'packages_changed' && Array.isArray(v)) return v.join(' · ');
    if (Array.isArray(v)) return v.join(field.startsWith('packages_') ? ', ' : ' + ');
    if (MONEY_FIELDS.has(field) && typeof v === 'number') {
      return v.toLocaleString('de-DE', { style: 'currency', currency: 'EUR' });
    }
    if (field === 'starts_at' && typeof v === 'string') {
      // 'YYYY-MM-DD HH:MM' → 'DD.MM. HH:MM'
      const [d, t] = v.split(' ');
      const [, m, day] = d.split('-');
      return `${day}.${m}. ${t}`;
    }
    return String(v);
  };
  return Object.entries(changes)
    // Statuswechsel steckt schon in der Aktion selbst ("storniert").
    .filter(([field]) => field !== 'status')
    .map(([field, c]) => {
      const label = FIELD_LABELS[field] ?? field;
      // Nur eine Seite gesetzt (Anlegen / Löschen / Einlösebetrag) → ohne Pfeil.
      if (c.from === null || c.from === undefined) return `${label}: ${fmt(field, c.to)}`;
      if (c.to === null || c.to === undefined)     return `${label}: ${fmt(field, c.from)}`;
      return `${label}: ${fmt(field, c.from)} → ${fmt(field, c.to)}`;
    });
}

export interface AuditLogEntry {
  id: string;
  entity_type: AuditEntityType;
  entity_id: string;
  action: string;
  employee_number: number | null;
  staff_name: string | null;
  user_label: string | null;
  changes: Record<string, { from: unknown; to: unknown }> | null;
  created_at: string;
}

/** Eintrag im "Änderungen"-Modal: Audit-Eintrag + Eckdaten der Reservierung. */
export interface DayAuditEntry extends AuditLogEntry {
  reservation: {
    guest_name: string;
    guest_first_name: string | null;
    party_size: number;
    starts_at: string;
    table_ids: number[];
    status: string;
  };
}

@Injectable({ providedIn: 'root' })
export class AuditLogService {
  private readonly http = inject(HttpClient);
  private readonly base = '/api/v1/admin/audit-log';

  /** Verlauf eines Objekts, neueste zuerst. Fehler → leere Liste (Verlauf ist reine Zusatzinfo). */
  /** subject: nur Einträge mit Bezug auf diesen Zeitraum (YYYY-MM-DD), z. B. angezeigte Woche. */
  forEntity(type: AuditEntityType, id?: string, subject?: { from: string; to: string }): Observable<AuditLogEntry[]> {
    let params = new HttpParams().set('entity_type', type);
    if (id) params = params.set('entity_id', id);
    if (subject) params = params.set('subject_from', subject.from).set('subject_to', subject.to);
    return this.http.get<{ entries: AuditLogEntry[] }>(this.base, { params }).pipe(
      map(res => res.entries),
      catchError(() => of([])),
    );
  }

  /**
   * Aktivitäts-Feed eines Typs über die letzten `days` Tage (inkl. heute), neueste
   * zuerst — z. B. alle Gutschein-Aktionen. Backend erlaubt max. 31 Tage.
   */
  feed(type: AuditEntityType, days: number, limit = 50): Observable<AuditLogEntry[]> {
    const to   = new Date();
    const from = new Date();
    from.setDate(to.getDate() - Math.min(Math.max(days, 1), 31) + 1);
    const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    const params = new HttpParams()
      .set('entity_type', type)
      .set('date_from', iso(from))
      .set('date_to', iso(to))
      .set('limit', String(limit));
    return this.http.get<{ entries: AuditLogEntry[] }>(this.base, { params }).pipe(
      map(res => res.entries),
      catchError(() => of([])),
    );
  }

  /** Alle Aktionen an Reservierungen eines Raums an einem Tag (Reservierungstag, nicht Aktionstag). */
  forVenueDay(venueId: string, date: string): Observable<DayAuditEntry[]> {
    const params = new HttpParams().set('venue_id', venueId).set('reservation_date', date);
    return this.http.get<{ entries: DayAuditEntry[] }>(this.base, { params }).pipe(map(res => res.entries));
  }
}
