import { Injectable, inject } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable, map } from 'rxjs';
import {
  Shift, AvailEntry, ShiftTemplate, SpSettings, WageEntry, SwapRequest, ShiftType, AvailType,
} from '../pages/schichtplanung/schichtplanung.component';

interface ApiShift {
  id: string; employee_id: string; date: string; type: string;
  start_time: string | null; end_time: string | null; note: string;
}

interface ApiAvail {
  id: string; employee_id: string; weekday: number; type: string;
}

interface ApiTemplate {
  id: string; name: string; entries: ShiftTemplate['entries'];
}

interface ApiSettings {
  overtime_limit: number; min_staff: number[];
  shift_times?: SpSettings['shiftTimes'] | null;
  user_shifts?: SpSettings['userShifts'] | null;
  guests_per_staff_per_hour: number;
  auto_close_after_minutes?: number;
}

interface ApiWage {
  id: string; employee_id: string; hourly_rate: number; minijob?: boolean;
}

// ── Plan-Prüfung (Arbeitszeitgesetz / Minijob) & Veröffentlichung ──────────

/** Codes aus ShiftPlanViolation (Backend) — Hinweise zum GEPLANTEN Plan. */
export type PlanViolationCode = 'max_hours' | 'rest_period' | 'rest_period_shortened' | 'overlap';

export interface PlanViolation {
  employeeId: string; date: string; code: PlanViolationCode;
  /** Messwert: Arbeitszeit (max_hours), Ruhezeit (rest_*), Überlappung (overlap) */
  minutes: number;
}

export interface MinijobForecast {
  employeeId: string; month: string;
  plannedCents: number; limitCents: number; rateCents: number;
  rateIsMinimumWage: boolean; exceeded: boolean;
}

export interface PlanCompliance { violations: PlanViolation[]; minijob: MinijobForecast[]; }

export type WeekPublicationStatus = 'draft' | 'published' | 'changed';

export interface WeekPublication {
  weekStart: string; status: WeekPublicationStatus;
  publishedAt: string | null; publishedBy: string | null;
  /** Wer beim (erneuten) Veröffentlichen benachrichtigt würde — nur bei 'changed'. */
  changedEmployeeIds: string[];
}

export interface PublishWeekResult {
  first: boolean; unchanged: boolean;
  notified: string[]; skipped: string[];
  status: WeekPublication;
}

export interface PlanActualRow {
  employeeId: string; date: string;
  plannedMinutes: number; actualMinutes: number;
  /** Stempelung läuft noch (zählt bis jetzt) */
  open: boolean;
}

export interface PlanVsActual { scope: 'all' | 'own'; rows: PlanActualRow[]; }

interface ApiWeekPublication {
  week_start: string; status: WeekPublicationStatus;
  published_at: string | null; published_by: string | null;
  changed_employee_ids: string[];
}

interface ApiSwap {
  id: string; from_employee_id: string; to_employee_id: string;
  date: string; status: string; note: string; created_at: number;
}

export type WorkingTimeViolation = 'max_hours' | 'missing_break_30' | 'missing_break_45' | 'rest_period';

interface ApiTimeClockEntry {
  id: string; employee_id: string; employee_name: string;
  clock_in_at: string; clock_out_at: string | null;
  note: string; duration_minutes: number; open: boolean;
  on_pause: boolean; pause_minutes: number; pause_started_at: string | null;
  pauses?: { start: string; end: string | null }[];
  violations: WorkingTimeViolation[];
  auto_closed_at?: string | null;
  auto_close_reason?: 'planned_end' | 'max_duration' | null;
  review_status?: 'pending' | 'confirmed' | null;
  self_reported_clock_out_at?: string | null;
  corrections?: ApiTimeClockCorrection[];
  deleted_at?: string | null;
  previous_needs_review?: ApiTimeClockEntry | null;
}

interface ApiTimeClockCorrection {
  at: string; by: string; kind: 'self_report' | 'correction' | 'confirm' | 'delete';
  clock_in: { from: string; to: string } | null;
  clock_out: { from: string | null; to: string } | null;
  reason: string | null;
}

/** Eine nachträgliche Änderung an Stempelzeiten (Verlauf, s. TimeClockEntry::corrections). */
export interface TimeClockCorrection {
  at: string; by: string; kind: 'self_report' | 'correction' | 'confirm' | 'delete';
  clockIn: { from: string; to: string } | null;
  clockOut: { from: string | null; to: string } | null;
  reason: string | null;
}

interface ApiTimeClockReport {
  entries: ApiTimeClockEntry[];
  deleted_entries?: ApiTimeClockEntry[];
  summary: { employee_id: string; employee_name: string; minutes: number; entry_count: number }[];
}

export interface TimeClockEntry {
  id: string;
  employeeId: string;
  employeeName: string;
  clockInAt: string;
  clockOutAt: string | null;
  note: string;
  durationMinutes: number;
  open: boolean;
  onPause: boolean;
  pauseMinutes: number;
  pauseStartedAt: string | null;
  /** Einzelne Pausen der Schicht; end = null → läuft noch. */
  pauses: { start: string; end: string | null }[];
  violations: WorkingTimeViolation[];
  /** Vergessenes Ausstempeln: vom System beendet (null = normal ausgestempelt) */
  autoClosedAt: string | null;
  autoCloseReason: 'planned_end' | 'max_duration' | null;
  /** null = nichts zu prüfen */
  reviewStatus: 'pending' | 'confirmed' | null;
  selfReportedClockOutAt: string | null;
  corrections: TimeClockCorrection[];
  /** Gelöschte Fehlstempelung (zählt nirgends, nur Nachweis) */
  deletedAt: string | null;
  /** Nur bei Check-in: letzter Eintrag, zu dem der Mitarbeiter sein Ende angeben soll */
  previousNeedsReview?: TimeClockEntry | null;
}

export interface TimeClockSummaryRow {
  employeeId: string;
  employeeName: string;
  minutes: number;
  entryCount: number;
}

export interface TimeClockReport {
  entries: TimeClockEntry[];
  /** Gelöschte Fehlstempelungen im Zeitraum — nur Nachweis, nicht in Summen */
  deletedEntries: TimeClockEntry[];
  summary: TimeClockSummaryRow[];
}

@Injectable({ providedIn: 'root' })
export class SchichtplanungService {
  private readonly http = inject(HttpClient);
  private readonly base = '/api/v1/admin/shift-plan';

  // ── Mapping API → Frontend ──────────────────────────────────────────────

  private toShift(a: ApiShift): Shift {
    return {
      id:         a.id,
      employeeId: a.employee_id,
      date:       a.date,
      type:       a.type as ShiftType,
      startTime:  a.start_time ?? '',
      endTime:    a.end_time   ?? '',
      note:       a.note,
    };
  }

  private toAvail(a: ApiAvail): AvailEntry {
    return { employeeId: a.employee_id, weekday: a.weekday, type: a.type as AvailType };
  }

  private toTemplate(a: ApiTemplate): ShiftTemplate {
    return { id: a.id, name: a.name, entries: a.entries };
  }

  private toSettings(a: ApiSettings): SpSettings {
    return {
      overtimeLimit:         a.overtime_limit,
      minStaff:              a.min_staff,
      shiftTimes:            a.shift_times ?? undefined,
      userShifts:            a.user_shifts ?? undefined,
      guestsPerStaffPerHour: a.guests_per_staff_per_hour,
      autoCloseAfterMinutes: a.auto_close_after_minutes ?? 720,
    };
  }

  private toWage(a: ApiWage): WageEntry {
    return { employeeId: a.employee_id, hourlyRate: a.hourly_rate, minijob: a.minijob ?? false };
  }

  private toPublication(a: ApiWeekPublication): WeekPublication {
    return {
      weekStart: a.week_start, status: a.status,
      publishedAt: a.published_at, publishedBy: a.published_by,
      changedEmployeeIds: a.changed_employee_ids,
    };
  }

  private toTimeClockEntry(a: ApiTimeClockEntry): TimeClockEntry {
    return {
      id:              a.id,
      employeeId:      a.employee_id,
      employeeName:    a.employee_name,
      clockInAt:       a.clock_in_at,
      clockOutAt:      a.clock_out_at,
      note:            a.note,
      durationMinutes: a.duration_minutes,
      open:            a.open,
      onPause:         a.on_pause,
      pauseMinutes:    a.pause_minutes,
      pauseStartedAt:  a.pause_started_at,
      pauses:          a.pauses ?? [],
      violations:      a.violations ?? [],
      autoClosedAt:    a.auto_closed_at ?? null,
      autoCloseReason: a.auto_close_reason ?? null,
      reviewStatus:    a.review_status ?? null,
      selfReportedClockOutAt: a.self_reported_clock_out_at ?? null,
      corrections: (a.corrections ?? []).map(c => ({
        at: c.at, by: c.by, kind: c.kind, reason: c.reason,
        clockIn:  c.clock_in,
        clockOut: c.clock_out,
      })),
      deletedAt: a.deleted_at ?? null,
      previousNeedsReview: a.previous_needs_review ? this.toTimeClockEntry(a.previous_needs_review) : null,
    };
  }

  private toSwap(a: ApiSwap): SwapRequest {
    return {
      id:             a.id,
      fromEmployeeId: a.from_employee_id,
      toEmployeeId:   a.to_employee_id,
      date:           a.date,
      status:         a.status as SwapRequest['status'],
      note:           a.note,
      createdAt:      a.created_at,
    };
  }

  // ── Shifts ──────────────────────────────────────────────────────────────

  loadShifts(from: string, to: string): Observable<Shift[]> {
    return new Observable(obs => {
      this.http.get<ApiShift[]>(`${this.base}/shifts?from=${from}&to=${to}`).subscribe({
        next: list => { obs.next(list.map(a => this.toShift(a))); obs.complete(); },
        error: err => obs.error(err),
      });
    });
  }

  // performedBy: Mitarbeiter-ID-Abfrage (Audit-Trail) — nur gesetzt, wenn sie in
  // Einstellungen → Rechte für die Schichtplanung aktiviert ist.

  /** ifAbsent: nur in eine freie Zelle (Kopieren/Schnellplanung) — sonst 409 statt Überschreiben. */
  upsertShift(shift: Omit<Shift, 'id'> & { id?: string }, performedBy?: number, ifAbsent = false): Observable<Shift> {
    const body = {
      employee_id: shift.employeeId, date: shift.date, type: shift.type,
      start_time:  shift.startTime  || null,
      end_time:    shift.endTime    || null,
      note:        shift.note       || null,
      performed_by_employee_number: performedBy,
      ...(ifAbsent ? { if_absent: true } : {}),
    };
    return new Observable(obs => {
      this.http.post<ApiShift>(`${this.base}/shifts`, body).subscribe({
        next: a => { obs.next(this.toShift(a)); obs.complete(); },
        error: err => obs.error(err),
      });
    });
  }

  /** source steuert nur die Beschriftung im Verlauf ("Vorwoche kopiert" / "Vorlage angewendet"). */
  bulkUpsertShifts(shifts: Shift[], source?: 'copy_week' | 'template', performedBy?: number): Observable<Shift[]> {
    const body = shifts.map(s => ({
      employee_id: s.employeeId, date: s.date, type: s.type,
      start_time:  s.startTime || null,
      end_time:    s.endTime   || null,
      note:        s.note      || null,
    }));
    return new Observable(obs => {
      // Body ist eine Liste → Audit-Angaben als Query-Parameter.
      const params: Record<string, string> = {};
      if (source)      params['source'] = source;
      if (performedBy) params['performed_by_employee_number'] = String(performedBy);
      this.http.post<ApiShift[]>(`${this.base}/shifts/bulk`, body, { params }).subscribe({
        next: list => { obs.next(list.map(a => this.toShift(a))); obs.complete(); },
        error: err => obs.error(err),
      });
    });
  }

  deleteShift(id: string, performedBy?: number): Observable<void> {
    const params: Record<string, string> = performedBy ? { performed_by_employee_number: String(performedBy) } : {};
    return this.http.delete<void>(`${this.base}/shifts/${id}`, { params });
  }

  /** context 'swap': Teil einer angenommenen Tauschanfrage — wird dann nicht separat protokolliert. */
  reassignShift(id: string, employeeId: string, context?: 'swap'): Observable<Shift> {
    return new Observable(obs => {
      this.http.patch<ApiShift>(`${this.base}/shifts/${id}/employee`, { employee_id: employeeId, context }).subscribe({
        next: a => { obs.next(this.toShift(a)); obs.complete(); },
        error: err => obs.error(err),
      });
    });
  }

  /** Drag & Drop: Schicht in eine andere (freie) Zelle verschieben. 409 = Ziel belegt. */
  moveShift(id: string, employeeId: string, date: string, performedBy?: number): Observable<Shift> {
    return this.http.patch<ApiShift>(`${this.base}/shifts/${id}/move`, {
      employee_id: employeeId, date, performed_by_employee_number: performedBy,
    }).pipe(map(a => this.toShift(a)));
  }

  // ── Plan-Prüfung & Veröffentlichung ─────────────────────────────────────

  loadCompliance(from: string, to: string): Observable<PlanCompliance> {
    return this.http.get<{
      violations: { employee_id: string; date: string; code: PlanViolationCode; minutes: number }[];
      minijob: { employee_id: string; month: string; planned_cents: number; limit_cents: number; rate_cents: number; rate_is_minimum_wage: boolean; exceeded: boolean }[];
    }>(`${this.base}/compliance`, { params: { from, to } }).pipe(map(r => ({
      violations: r.violations.map(v => ({ employeeId: v.employee_id, date: v.date, code: v.code, minutes: v.minutes })),
      minijob: r.minijob.map(m => ({
        employeeId: m.employee_id, month: m.month,
        plannedCents: m.planned_cents, limitCents: m.limit_cents, rateCents: m.rate_cents,
        rateIsMinimumWage: m.rate_is_minimum_wage, exceeded: m.exceeded,
      })),
    })));
  }

  loadPublication(weekStart: string): Observable<WeekPublication> {
    return this.http.get<ApiWeekPublication>(`${this.base}/publication`, { params: { week: weekStart } })
      .pipe(map(a => this.toPublication(a)));
  }

  publishWeek(weekStart: string, notify: boolean, performedBy?: number): Observable<PublishWeekResult> {
    return this.http.post<{ first: boolean; unchanged: boolean; notified: string[]; skipped: string[]; status: ApiWeekPublication }>(
      `${this.base}/publication`, { week: weekStart, notify, performed_by_employee_number: performedBy },
    ).pipe(map(r => ({ ...r, status: this.toPublication(r.status) })));
  }

  // ── Availability ────────────────────────────────────────────────────────

  loadAvailability(): Observable<AvailEntry[]> {
    return new Observable(obs => {
      this.http.get<ApiAvail[]>(`${this.base}/availability`).subscribe({
        next: list => { obs.next(list.map(a => this.toAvail(a))); obs.complete(); },
        error: err => obs.error(err),
      });
    });
  }

  upsertAvailability(employeeId: string, weekday: number, type: AvailType): Observable<AvailEntry> {
    return new Observable(obs => {
      this.http.put<ApiAvail>(`${this.base}/availability`, { employee_id: employeeId, weekday, type }).subscribe({
        next: a => { obs.next(this.toAvail(a)); obs.complete(); },
        error: err => obs.error(err),
      });
    });
  }

  deleteAvailability(employeeId: string, weekday: number): Observable<void> {
    return this.http.delete<void>(`${this.base}/availability/${employeeId}/${weekday}`);
  }

  // ── Templates ───────────────────────────────────────────────────────────

  loadTemplates(): Observable<ShiftTemplate[]> {
    return new Observable(obs => {
      this.http.get<ApiTemplate[]>(`${this.base}/templates`).subscribe({
        next: list => { obs.next(list.map(a => this.toTemplate(a))); obs.complete(); },
        error: err => obs.error(err),
      });
    });
  }

  createTemplate(name: string, entries: ShiftTemplate['entries']): Observable<ShiftTemplate> {
    return new Observable(obs => {
      this.http.post<ApiTemplate>(`${this.base}/templates`, { name, entries }).subscribe({
        next: a => { obs.next(this.toTemplate(a)); obs.complete(); },
        error: err => obs.error(err),
      });
    });
  }

  deleteTemplate(id: string): Observable<void> {
    return this.http.delete<void>(`${this.base}/templates/${id}`);
  }

  // ── Settings ────────────────────────────────────────────────────────────

  loadSettings(): Observable<SpSettings> {
    return new Observable(obs => {
      this.http.get<ApiSettings>(`${this.base}/settings`).subscribe({
        next: a => { obs.next(this.toSettings(a)); obs.complete(); },
        error: err => obs.error(err),
      });
    });
  }

  saveSettings(settings: SpSettings): Observable<SpSettings> {
    const body = {
      overtime_limit:             settings.overtimeLimit,
      min_staff:                  settings.minStaff,
      shift_times:                settings.shiftTimes ?? null,
      user_shifts:                settings.userShifts ?? null,
      guests_per_staff_per_hour:  settings.guestsPerStaffPerHour,
      auto_close_after_minutes:   settings.autoCloseAfterMinutes,
    };
    return new Observable(obs => {
      this.http.put<ApiSettings>(`${this.base}/settings`, body).subscribe({
        next: a => { obs.next(this.toSettings(a)); obs.complete(); },
        error: err => obs.error(err),
      });
    });
  }

  // ── Wages ───────────────────────────────────────────────────────────────

  loadWages(): Observable<WageEntry[]> {
    return new Observable(obs => {
      this.http.get<ApiWage[]>(`${this.base}/wages`).subscribe({
        next: list => { obs.next(list.map(a => this.toWage(a))); obs.complete(); },
        error: err => obs.error(err),
      });
    });
  }

  setWage(employeeId: string, hourlyRate: number, minijob?: boolean): Observable<void> {
    return this.http.put<void>(`${this.base}/wages/${employeeId}`, {
      hourly_rate: hourlyRate,
      ...(minijob !== undefined ? { minijob } : {}),
    });
  }

  // ── Swaps ────────────────────────────────────────────────────────────────

  loadSwaps(): Observable<SwapRequest[]> {
    return new Observable(obs => {
      this.http.get<ApiSwap[]>(`${this.base}/swaps`).subscribe({
        next: list => { obs.next(list.map(a => this.toSwap(a))); obs.complete(); },
        error: err => obs.error(err),
      });
    });
  }

  createSwap(req: Omit<SwapRequest, 'id' | 'createdAt'>): Observable<SwapRequest> {
    const body = {
      from_employee_id: req.fromEmployeeId, to_employee_id: req.toEmployeeId,
      date: req.date, note: req.note || null,
    };
    return new Observable(obs => {
      this.http.post<ApiSwap>(`${this.base}/swaps`, body).subscribe({
        next: a => { obs.next(this.toSwap(a)); obs.complete(); },
        error: err => obs.error(err),
      });
    });
  }

  updateSwapStatus(id: string, status: 'pending' | 'accepted' | 'rejected', performedBy?: number): Observable<SwapRequest> {
    return new Observable(obs => {
      this.http.patch<ApiSwap>(`${this.base}/swaps/${id}`, { status, performed_by_employee_number: performedBy }).subscribe({
        next: a => { obs.next(this.toSwap(a)); obs.complete(); },
        error: err => obs.error(err),
      });
    });
  }

  deleteSwap(id: string): Observable<void> {
    return this.http.delete<void>(`${this.base}/swaps/${id}`);
  }

  // ── Zeiterfassung (Stempeluhr) ─────────────────────────────────────────

  checkIn(employeeId: string): Observable<TimeClockEntry> {
    return new Observable(obs => {
      this.http.post<ApiTimeClockEntry>(`${this.base}/time-clock/check-in`, { employee_id: employeeId }).subscribe({
        next: a => { obs.next(this.toTimeClockEntry(a)); obs.complete(); },
        error: err => obs.error(err),
      });
    });
  }

  checkOut(employeeId: string, note?: string): Observable<TimeClockEntry> {
    return new Observable(obs => {
      this.http.post<ApiTimeClockEntry>(`${this.base}/time-clock/check-out`, { employee_id: employeeId, note: note || null }).subscribe({
        next: a => { obs.next(this.toTimeClockEntry(a)); obs.complete(); },
        error: err => obs.error(err),
      });
    });
  }

  pauseStart(employeeId: string): Observable<TimeClockEntry> {
    return new Observable(obs => {
      this.http.post<ApiTimeClockEntry>(`${this.base}/time-clock/pause-start`, { employee_id: employeeId }).subscribe({
        next: a => { obs.next(this.toTimeClockEntry(a)); obs.complete(); },
        error: err => obs.error(err),
      });
    });
  }

  pauseEnd(employeeId: string): Observable<TimeClockEntry> {
    return new Observable(obs => {
      this.http.post<ApiTimeClockEntry>(`${this.base}/time-clock/pause-end`, { employee_id: employeeId }).subscribe({
        next: a => { obs.next(this.toTimeClockEntry(a)); obs.complete(); },
        error: err => obs.error(err),
      });
    });
  }

  /**
   * `employeeNumber` identifiziert die aufrufende Person (Mitarbeiter-ID-
   * Abfrage in der Zeiterfassung) — das Backend entscheidet serverseitig
   * anhand der ECHTEN Rolle, ob alle oder nur die eigenen Einträge zurückkommen.
   */
  loadTimeClockLive(employeeNumber: number): Observable<TimeClockEntry[]> {
    return new Observable(obs => {
      this.http.get<ApiTimeClockEntry[]>(`${this.base}/time-clock/live?employeeNumber=${employeeNumber}`).subscribe({
        next: list => { obs.next(list.map(a => this.toTimeClockEntry(a))); obs.complete(); },
        error: err => obs.error(err),
      });
    });
  }

  loadTimeClockReport(from: string, to: string, employeeNumber: number): Observable<TimeClockReport> {
    return new Observable(obs => {
      this.http.get<ApiTimeClockReport>(`${this.base}/time-clock/report?from=${from}&to=${to}&employeeNumber=${employeeNumber}`).subscribe({
        next: r => {
          obs.next({
            entries: r.entries.map(a => this.toTimeClockEntry(a)),
            deletedEntries: (r.deleted_entries ?? []).map(a => this.toTimeClockEntry(a)),
            summary: r.summary.map(s => ({
              employeeId: s.employee_id, employeeName: s.employee_name,
              minutes: s.minutes, entryCount: s.entry_count,
            })),
          });
          obs.complete();
        },
        error: err => obs.error(err),
      });
    });
  }

  /** Soll (Schichtplan) vs. Ist (Stempeluhr) — gleiche Sichtbarkeitsregel wie der Report. */
  loadPlanVsActual(from: string, to: string, employeeNumber: number): Observable<PlanVsActual> {
    return this.http.get<{ scope: 'all' | 'own'; rows: { employee_id: string; date: string; planned_minutes: number; actual_minutes: number; open: boolean }[] }>(
      `${this.base}/time-clock/plan-vs-actual`, { params: { from, to, employeeNumber } },
    ).pipe(map(r => ({
      scope: r.scope,
      rows: r.rows.map(x => ({ employeeId: x.employee_id, date: x.date, plannedMinutes: x.planned_minutes, actualMinutes: x.actual_minutes, open: x.open })),
    })));
  }

  // ── Vergessenes Ausstempeln: prüfen / korrigieren / Angabe des Mitarbeiters ──

  /** Zu prüfende Einträge — leer mit canReview=false ohne Berechtigung "zeiterfassung.korrigieren". */
  loadTimeClockReview(employeeNumber: number): Observable<{ canReview: boolean; entries: TimeClockEntry[] }> {
    return this.http.get<{ can_review: boolean; entries: ApiTimeClockEntry[] }>(
      `${this.base}/time-clock/review`, { params: { employeeNumber } },
    ).pipe(map(r => ({ canReview: r.can_review, entries: r.entries.map(e => this.toTimeClockEntry(e)) })));
  }

  /** clockIn/clockOut als "YYYY-MM-DDTHH:mm" (lokale Zeit, wie datetime-local). */
  reviewTimeClockEntry(id: string, employeeNumber: number, action: 'confirm' | 'correct' | 'delete',
                       correction?: { clockIn?: string; clockOut?: string; reason: string }): Observable<TimeClockEntry> {
    return this.http.post<ApiTimeClockEntry>(`${this.base}/time-clock/entries/${id}/review`, {
      employeeNumber, action,
      clock_in: correction?.clockIn, clock_out: correction?.clockOut, reason: correction?.reason || null,
    }).pipe(map(a => this.toTimeClockEntry(a)));
  }

  reportForgottenClockOut(id: string, employeeId: string, clockOut: string): Observable<TimeClockEntry> {
    return this.http.post<ApiTimeClockEntry>(`${this.base}/time-clock/entries/${id}/report-clock-out`, {
      employee_id: employeeId, clock_out: clockOut,
    }).pipe(map(a => this.toTimeClockEntry(a)));
  }

  // ── PDF per Mail ────────────────────────────────────────────────────────

  sendPdf(employeeIds: string[], pdfBase64: string, weekLabel: string, fileName: string): Observable<{ sent: string[]; skipped: string[] }> {
    return this.http.post<{ sent: string[]; skipped: string[] }>(`${this.base}/send-pdf`, {
      employee_ids: employeeIds,
      pdf_base64:   pdfBase64,
      week_label:   weekLabel,
      file_name:    fileName,
    });
  }
}
