import { Injectable, inject } from '@angular/core';
import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { Observable, catchError, from, map, switchMap, throwError } from 'rxjs';

interface ApiDatevEmployee {
  id: string; name: string; employee_number: number; active: boolean; personnel_number: string | null;
  /** abweichende Lohnart; null = Standard-Lohnart */
  lohnart: string | null;
  excluded: boolean;
}

interface ApiDatevSettings {
  berater_nr: string | null;
  mandanten_nr: string | null;
  lohnart_stunden: string | null;
  employees: ApiDatevEmployee[];
  can_edit: boolean;
}

interface ApiDatevPreview {
  month: string;
  exportable: boolean;
  blockers: string[];
  warnings: string[];
  total_net_minutes: number;
  lines: {
    employee_id: string; employee_name: string; personnel_number: string | null;
    entry_count: number; gross_minutes: number; pause_minutes: number; net_minutes: number; net_hours: number;
    lohnart: string | null; excluded: boolean;
  }[];
}

/**
 * Wie ein Mitarbeiter exportiert wird:
 *  - default:  Standard-Lohnart
 *  - custom:   eigene Lohnart (z. B. Minijob)
 *  - excluded: gar nicht (z. B. festes Monatsgehalt)
 */
export type DatevEmployeeMode = 'default' | 'custom' | 'excluded';

export interface DatevEmployee {
  id: string; name: string; employeeNumber: number; active: boolean; personnelNumber: string;
  mode: DatevEmployeeMode;
  /** nur bei mode === 'custom' relevant */
  lohnart: string;
}

export interface DatevSettings {
  beraterNr: string;
  mandantenNr: string;
  lohnartStunden: string;
  employees: DatevEmployee[];
  canEdit: boolean;
}

export interface DatevPreviewLine {
  employeeId: string; employeeName: string; personnelNumber: string | null;
  entryCount: number; grossMinutes: number; pauseMinutes: number; netMinutes: number; netHours: number;
  lohnart: string | null; excluded: boolean;
}

export interface DatevPreview {
  month: string;
  exportable: boolean;
  blockers: string[];
  warnings: string[];
  totalNetMinutes: number;
  lines: DatevPreviewLine[];
}

/**
 * DATEV-LODAS-Export der Zeiterfassung. `employeeNumber` identifiziert — wie
 * beim Report — die Person, die die Zeiterfassung geöffnet hat; die Berechtigung
 * prüft ausschließlich der Server (ShiftPlanController).
 */
@Injectable({ providedIn: 'root' })
export class DatevExportService {
  private readonly http = inject(HttpClient);
  private readonly base = '/api/v1/admin/shift-plan/time-clock/datev';

  loadSettings(employeeNumber: number): Observable<DatevSettings> {
    return this.http
      .get<ApiDatevSettings>(`${this.base}/settings`, { params: { employeeNumber } })
      .pipe(map(a => this.toSettings(a)));
  }

  saveSettings(employeeNumber: number, s: Omit<DatevSettings, 'canEdit'>): Observable<DatevSettings> {
    const personnelNumbers: Record<string, string> = {};
    const lohnarten: Record<string, string> = {};
    const excluded: string[] = [];
    for (const e of s.employees) {
      personnelNumbers[e.id] = e.personnelNumber.trim();
      if (e.mode === 'custom') lohnarten[e.id] = e.lohnart.trim();
      if (e.mode === 'excluded') excluded.push(e.id);
    }

    return this.http
      .put<ApiDatevSettings>(`${this.base}/settings`, {
        berater_nr:        s.beraterNr.trim(),
        mandanten_nr:      s.mandantenNr.trim(),
        lohnart_stunden:   s.lohnartStunden.trim(),
        personnel_numbers: personnelNumbers,
        lohnarten,
        excluded,
      }, { params: { employeeNumber } })
      .pipe(map(a => this.toSettings(a)));
  }

  preview(month: string, employeeNumber: number): Observable<DatevPreview> {
    return this.http
      .get<ApiDatevPreview>(`${this.base}/preview`, { params: { month, employeeNumber } })
      .pipe(map(a => ({
        month:           a.month,
        exportable:      a.exportable,
        blockers:        a.blockers,
        warnings:        a.warnings,
        totalNetMinutes: a.total_net_minutes,
        lines: a.lines.map(l => ({
          employeeId: l.employee_id, employeeName: l.employee_name, personnelNumber: l.personnel_number,
          entryCount: l.entry_count, grossMinutes: l.gross_minutes, pauseMinutes: l.pause_minutes,
          netMinutes: l.net_minutes, netHours: l.net_hours,
          lohnart: l.lohnart, excluded: l.excluded,
        })),
      })));
  }

  /**
   * Lädt die LODAS-Datei als Blob (per HttpClient statt Link, damit der JWT-
   * Header mitgeht). Bei 4xx steckt die JSON-Fehlermeldung im Blob — die wird
   * hier ausgepackt, damit der Aufrufer wie gewohnt `err.error.error` lesen kann.
   */
  download(month: string, employeeNumber: number): Observable<{ blob: Blob; fileName: string }> {
    return this.http
      .get(`${this.base}/export`, { params: { month, employeeNumber }, observe: 'response', responseType: 'blob' })
      .pipe(
        map(res => ({
          blob:     res.body ?? new Blob(),
          fileName: this.fileNameFrom(res.headers.get('Content-Disposition')) ?? `DATEV_LODAS_${month}.txt`,
        })),
        catchError((err: HttpErrorResponse) => {
          if (!(err.error instanceof Blob)) return throwError(() => err);
          return from(err.error.text()).pipe(
            switchMap(text => {
              let parsed: unknown = null;
              try { parsed = JSON.parse(text); } catch { /* kein JSON — Originalfehler weiterreichen */ }
              return throwError(() => ({ status: err.status, error: parsed }));
            }),
          );
        }),
      );
  }

  private fileNameFrom(disposition: string | null): string | null {
    const match = disposition?.match(/filename="?([^";]+)"?/i);
    return match ? match[1] : null;
  }

  private toSettings(a: ApiDatevSettings): DatevSettings {
    return {
      beraterNr:      a.berater_nr ?? '',
      mandantenNr:    a.mandanten_nr ?? '',
      lohnartStunden: a.lohnart_stunden ?? '',
      canEdit:        a.can_edit,
      employees: a.employees.map(e => ({
        id: e.id, name: e.name, employeeNumber: e.employee_number, active: e.active,
        personnelNumber: e.personnel_number ?? '',
        mode:    e.excluded ? 'excluded' : (e.lohnart ? 'custom' : 'default'),
        lohnart: e.lohnart ?? '',
      })),
    };
  }
}
