import { Injectable, inject } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable } from 'rxjs';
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
}

interface ApiWage {
  id: string; employee_id: string; hourly_rate: number;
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
}

interface ApiTimeClockReport {
  entries: ApiTimeClockEntry[];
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
}

export interface TimeClockSummaryRow {
  employeeId: string;
  employeeName: string;
  minutes: number;
  entryCount: number;
}

export interface TimeClockReport {
  entries: TimeClockEntry[];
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
    };
  }

  private toWage(a: ApiWage): WageEntry {
    return { employeeId: a.employee_id, hourlyRate: a.hourly_rate };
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

  upsertShift(shift: Omit<Shift, 'id'> & { id?: string }, performedBy?: number): Observable<Shift> {
    const body = {
      employee_id: shift.employeeId, date: shift.date, type: shift.type,
      start_time:  shift.startTime  || null,
      end_time:    shift.endTime    || null,
      note:        shift.note       || null,
      performed_by_employee_number: performedBy,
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

  setWage(employeeId: string, hourlyRate: number): Observable<void> {
    return this.http.put<void>(`${this.base}/wages/${employeeId}`, { hourly_rate: hourlyRate });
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
