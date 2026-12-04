import { Component, DestroyRef, OnInit, computed, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import jsPDF from 'jspdf';
import autoTable from 'jspdf-autotable';
import { SchichtplanungService, TimeClockCorrection, TimeClockEntry, TimeClockSummaryRow, WorkingTimeViolation } from '../../services/schichtplanung.service';
import { VerifiedStaff } from '../../services/staff.service';
import { StaffIdPromptComponent } from '../../shared/staff-id-prompt/staff-id-prompt.component';
import { PermissionsService } from '../../services/permissions.service';
import { TimeRangeInputComponent } from './time-range-input/time-range-input.component';
import { DatevExportDialogComponent } from './datev-export-dialog/datev-export-dialog.component';

@Component({
  selector: 'app-zeiterfassung',
  standalone: true,
  imports: [CommonModule, FormsModule, MatIconModule, TranslateModule, StaffIdPromptComponent, DatevExportDialogComponent, TimeRangeInputComponent],
  templateUrl: './zeiterfassung.component.html',
  styleUrl: './zeiterfassung.component.scss',
})
export class ZeiterfassungComponent implements OnInit {
  private readonly spService    = inject(SchichtplanungService);
  private readonly permissions  = inject(PermissionsService);
  private readonly translate    = inject(TranslateService);
  private readonly destroyRef   = inject(DestroyRef);

  infoOpen = false;

  // ── Identifikation beim Öffnen der Seite ────────────────────────────────
  // Wer die Seite sieht, muss sich per Mitarbeiter-Nummer identifizieren,
  // damit Admin alle Werte sieht und einzelne Mitarbeiter nur ihre eigenen
  // (serverseitig erzwungen in ShiftPlanController). Bewusst KEIN Speichern
  // über die Session hinweg — bei jedem Seitenaufruf erneut abfragen.
  readonly identifiedStaff  = signal<(VerifiedStaff & { employeeNumber: number }) | null>(null);
  readonly identifyPromptOpen = signal(true);

  readonly canSeeAll = computed(() => {
    const staff = this.identifiedStaff();
    return !!staff && this.permissions.can(staff.role, 'zeiterfassung.alle_mitarbeiter');
  });

  // DATEV-Export: nur für Personen, die alle Mitarbeiter sehen dürfen — der
  // Server prüft das zusätzlich selbst (ShiftPlanController::datevPreview/-Export).
  readonly datevOpen = signal(false);

  readonly stempelPromptOpen = signal(false);
  readonly timeClockBusy     = signal(false);
  readonly timeClockMessage  = signal<string | null>(null);
  readonly timeClockError    = signal(false);

  // Mitarbeiter ist eingecheckt und hat sich identifiziert, aber noch keine
  // Aktion gewählt — Pause und Auschecken sind zwei getrennte Buttons statt
  // eines einzelnen Toggles, weil sich sonst nicht sagen lässt, welche der
  // beiden Aktionen gemeint war.
  readonly pendingActionStaff = signal<(VerifiedStaff & { employeeNumber: number }) | null>(null);
  readonly pendingActionEntry = computed<TimeClockEntry | undefined>(() => {
    const staff = this.pendingActionStaff();
    return staff ? this.liveEntries().find(e => e.employeeId === staff.id) : undefined;
  });

  readonly liveLoading = signal(true);
  readonly liveEntries = signal<TimeClockEntry[]>([]);

  readonly reportLoading = signal(true);
  readonly reportSummary = signal<TimeClockSummaryRow[]>([]);
  readonly reportEntries = signal<TimeClockEntry[]>([]);
  readonly reportDeleted = signal<TimeClockEntry[]>([]);

  reportFrom = this.toIso(new Date(new Date().setDate(new Date().getDate() - 7)));
  reportTo   = this.toIso(new Date());

  readonly checkOutTarget  = signal<TimeClockEntry | null>(null);
  readonly checkOutSaving  = signal(false);
  readonly checkOutError   = signal<string | null>(null);
  checkOutNoteInput = '';

  readonly pauseToggleBusyId = signal<string | null>(null);

  readonly notedEntries = computed(() => this.reportEntries().filter(e => !!e.note));

  // ── Schichten-Detail pro Mitarbeiter (bisher nur im PDF-Export einsehbar) ──
  readonly shiftsDetailFor = signal<TimeClockSummaryRow | null>(null);

  readonly shiftsDetailEntries = computed(() => {
    const row = this.shiftsDetailFor();
    if (!row) return [];
    // Gelöschte Fehlstempelungen durchgestrichen mit anzeigen (Nachweis), gezählt werden sie nicht.
    return [...this.reportEntries(), ...this.reportDeleted()]
      .filter(e => e.employeeId === row.employeeId)
      .sort((a, b) => b.clockInAt.localeCompare(a.clockInAt));
  });

  openShiftsDetail(row: TimeClockSummaryRow): void {
    this.shiftsDetailFor.set(row);
  }

  closeShiftsDetail(): void {
    this.shiftsDetailFor.set(null);
  }

  // ── Arbeitszeitgesetz-Warnungen (§3/§4/§5 ArbZG) ─────────────────────────
  // Nur Hinweise, keine Blockade — s. WorkingTimeComplianceChecker im Backend.
  private static readonly VIOLATION_LABELS: Record<WorkingTimeViolation, string> = {
    max_hours:        'zeiterfassung.violation_max_hours',
    missing_break_45: 'zeiterfassung.violation_break_45',
    missing_break_30: 'zeiterfassung.violation_break_30',
    rest_period:      'zeiterfassung.violation_rest',
  };

  readonly reportViolationCount = computed(
    () => this.reportEntries().filter(e => e.violations.length > 0).length,
  );

  /**
   * Verstöße unter den GERADE eingecheckten Mitarbeitern — im Gegensatz zu
   * reportViolationCount() rückblickend, ist das die Frühwarnung: der Verstoß
   * läuft noch, der Chef kann jetzt noch eingreifen (Pause schicken, auschecken
   * lassen), statt es erst hinterher im Report zu sehen.
   */
  readonly liveViolationCount = computed(
    () => this.liveEntries().filter(e => e.violations.length > 0).length,
  );

  violationTooltip(violations: WorkingTimeViolation[]): string {
    return violations
      .map(v => this.translate.instant(ZeiterfassungComponent.VIOLATION_LABELS[v]))
      .join(' · ');
  }

  employeeHasViolation(employeeId: string): boolean {
    return this.reportEntries().some(e => e.employeeId === employeeId && e.violations.length > 0);
  }

  // ── Übersicht: Kennzahlen + Balken für die Auswertung ────────────────────
  readonly totalMinutes = computed(() => this.reportSummary().reduce((sum, s) => sum + s.minutes, 0));
  readonly maxEmployeeMinutes = computed(() => Math.max(1, ...this.reportSummary().map(s => s.minutes)));

  readonly avgMinutesPerDay = computed(() => {
    const days = this.daysBetween(this.reportFrom, this.reportTo);
    return Math.round(this.totalMinutes() / days);
  });

  activePreset: 'today' | 'week' | 'month' | null = 'week';

  ngOnInit(): void {
    // Daten werden erst nach erfolgreicher Identifikation geladen, s. onIdentified().
  }

  onIdentified(staff: VerifiedStaff & { employeeNumber: number }): void {
    this.identifiedStaff.set(staff);
    this.identifyPromptOpen.set(false);
    this.loadLiveEntries();
    this.loadReport();
    this.loadReview();
    this.startLivePolling();
  }

  // ── Vergessenes Ausstempeln: Prüfen durch die Leitung ───────────────────
  // Das System beendet vergessene Stempelungen nach der Höchstdauer (Backend-Job)
  // und markiert sie "zu prüfen". Wer die Berechtigung "zeiterfassung.korrigieren"
  // hat, bestätigt oder korrigiert sie hier — jede Änderung steht im Verlauf.
  readonly canReview     = signal(false);
  readonly reviewEntries = signal<TimeClockEntry[]>([]);
  readonly reviewOpen    = signal(false);
  readonly reviewBusyId  = signal<string | null>(null);
  readonly reviewError   = signal<{ id: string; message: string } | null>(null);
  readonly correctingId  = signal<string | null>(null);
  correctIn = ''; correctOut = ''; correctReason = '';

  loadReview(): void {
    const staff = this.identifiedStaff();
    if (!staff) return;
    this.spService.loadTimeClockReview(staff.employeeNumber).subscribe({
      next: r => {
        this.canReview.set(r.canReview);
        this.reviewEntries.set(r.entries);
        if (r.entries.length === 0) this.reviewOpen.set(false);
      },
      error: () => { this.canReview.set(false); this.reviewEntries.set([]); },
    });
  }

  confirmReview(entry: TimeClockEntry): void {
    this.runReview(entry, 'confirm');
  }

  startCorrect(entry: TimeClockEntry): void {
    this.correctIn     = this.toLocalInput(entry.clockInAt);
    this.correctOut    = entry.clockOutAt ? this.toLocalInput(entry.clockOutAt) : '';
    this.correctReason = '';
    this.reviewError.set(null);
    this.deletingId.set(null);
    this.correctingId.set(entry.id);
  }

  /** Schnellwahl fürs Ende: die Angabe des Mitarbeiters (die bisherige Zeit steht schon in der Zeile darüber). */
  correctSuggestions(entry: TimeClockEntry): { label: string; value: string }[] {
    if (!entry.selfReportedClockOutAt) return [];
    const time = new Date(entry.selfReportedClockOutAt).toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' });
    return [{ label: this.translate.instant('zeiterfassung.tri_self', { time }), value: entry.selfReportedClockOutAt }];
  }

  saveCorrect(entry: TimeClockEntry): void {
    this.runReview(entry, 'correct', { clockIn: this.correctIn, clockOut: this.correctOut, reason: this.correctReason });
  }

  // Löschen einer Fehlstempelung (Schicht-Details): Grund ist Pflicht, bleibt im Verlauf.
  readonly deletingId = signal<string | null>(null);
  deleteReason = '';

  startDelete(entry: TimeClockEntry): void {
    this.deleteReason = '';
    this.reviewError.set(null);
    this.correctingId.set(null);
    this.deletingId.set(entry.id);
  }

  confirmDelete(entry: TimeClockEntry): void {
    this.runReview(entry, 'delete', { reason: this.deleteReason });
  }

  /** Korrigieren/Löschen in den Schicht-Details: nur abgeschlossene, nicht gelöschte Einträge. */
  canEditEntry(e: TimeClockEntry): boolean {
    return this.canReview() && !!e.clockOutAt && !e.deletedAt;
  }

  private runReview(entry: TimeClockEntry, action: 'confirm' | 'correct' | 'delete', correction?: { clockIn?: string; clockOut?: string; reason: string }): void {
    const staff = this.identifiedStaff();
    if (!staff || this.reviewBusyId()) return;
    this.reviewBusyId.set(entry.id);
    this.reviewError.set(null);
    this.spService.reviewTimeClockEntry(entry.id, staff.employeeNumber, action, correction).subscribe({
      next: () => {
        this.reviewBusyId.set(null);
        this.correctingId.set(null);
        this.deletingId.set(null);
        this.loadReview();
        this.loadReport();
      },
      error: err => {
        this.reviewBusyId.set(null);
        this.reviewError.set({ id: entry.id, message: err?.error?.error ?? this.translate.instant('zeiterfassung.review_failed') });
      },
    });
  }

  // ── Vergessenes Ausstempeln: Angabe des Mitarbeiters beim Einstempeln ────
  readonly forgotten      = signal<{ staff: VerifiedStaff & { employeeNumber: number }; entry: TimeClockEntry } | null>(null);
  readonly forgottenBusy  = signal(false);
  readonly forgottenError = signal<string | null>(null);
  forgottenOut = '';

  private askForForgottenClockOut(staff: VerifiedStaff & { employeeNumber: number }, entry: TimeClockEntry): void {
    this.forgottenOut = entry.clockOutAt ? this.toLocalInput(entry.clockOutAt) : '';
    this.forgottenError.set(null);
    this.forgotten.set({ staff, entry });
  }

  /** "Stimmt so" übernimmt die automatische Zeit, sonst die eingegebene. */
  submitForgotten(keepAutomatic = false): void {
    const f = this.forgotten();
    if (!f || this.forgottenBusy()) return;
    const clockOut = keepAutomatic && f.entry.clockOutAt ? this.toLocalInput(f.entry.clockOutAt) : this.forgottenOut;
    this.forgottenBusy.set(true);
    this.forgottenError.set(null);
    this.spService.reportForgottenClockOut(f.entry.id, f.staff.id, clockOut).subscribe({
      next: () => {
        this.forgottenBusy.set(false);
        this.forgotten.set(null);
        this.timeClockError.set(false);
        this.timeClockMessage.set(this.translate.instant('zeiterfassung.forgotten_saved', { name: f.staff.name }));
        this.loadReport();
        this.loadReview();
      },
      error: err => {
        this.forgottenBusy.set(false);
        this.forgottenError.set(err?.error?.error ?? this.translate.instant('zeiterfassung.review_failed'));
      },
    });
  }

  /** Endzeit für die Rückfrage — mit Datum, wenn sie nicht am Einstempel-Tag liegt (Nachtschicht/Höchstdauer). */
  forgottenOutLabel(e: TimeClockEntry): string {
    if (!e.clockOutAt) return '';
    const out = new Date(e.clockOutAt);
    const time = out.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' });
    return out.toDateString() === new Date(e.clockInAt).toDateString()
      ? time
      : `${out.toLocaleDateString('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit' })} ${time}`;
  }

  /** Später: die Leitung klärt es in der Prüfung. */
  skipForgotten(): void { this.forgotten.set(null); }

  autoCloseText(e: TimeClockEntry): string {
    if (!e.autoClosedAt) return '';
    return this.translate.instant(e.autoCloseReason === 'planned_end' ? 'zeiterfassung.auto_planned_end' : 'zeiterfassung.auto_max_duration');
  }

  correctionText(c: TimeClockCorrection): string {
    const t = (iso: string | null) => iso ? this.formatDateTime(iso) : '—';
    const parts: string[] = [];
    if (c.clockIn)  parts.push(this.translate.instant('zeiterfassung.corr_in',  { from: t(c.clockIn.from),  to: t(c.clockIn.to) }));
    if (c.clockOut) parts.push(this.translate.instant('zeiterfassung.corr_out', { from: t(c.clockOut.from), to: t(c.clockOut.to) }));
    const head = this.translate.instant('zeiterfassung.corr_kind_' + c.kind, { by: c.by, at: this.formatDateTime(c.at) });
    const reason = c.reason ? ` („${c.reason}“)` : '';
    if (c.kind === 'delete') return head + reason;
    const what = parts.length ? parts.join(', ') : this.translate.instant('zeiterfassung.corr_unchanged');
    return `${head}: ${what}${reason}`;
  }

  /** ISO → "YYYY-MM-DDTHH:mm" in lokaler Zeit (Wert für <input type="datetime-local">). */
  private toLocalInput(iso: string): string {
    const d = new Date(iso);
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
  }

  /**
   * Aktualisiert die Liste der aktuell Eingecheckten alle 60s automatisch,
   * damit eine ArbZG-Warnung (z.B. "über 6 Std. ohne Pause") sichtbar wird,
   * SOBALD sie eintritt — ohne dass jemand die Seite neu laden muss.
   */
  private startLivePolling(): void {
    // Prüfliste mit: der Hintergrund-Job kann jederzeit eine Stempelung beenden.
    const intervalId = setInterval(() => { this.loadLiveEntries(); this.loadReview(); }, 60_000);
    this.destroyRef.onDestroy(() => clearInterval(intervalId));
  }

  private toIso(date: Date): string {
    return new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().split('T')[0];
  }

  private daysBetween(from: string, to: string): number {
    const diff = new Date(to).getTime() - new Date(from).getTime();
    return Math.max(1, Math.round(diff / 86_400_000) + 1);
  }

  setPreset(preset: 'today' | 'week' | 'month'): void {
    const now = new Date();
    this.activePreset = preset;

    if (preset === 'today') {
      this.reportFrom = this.toIso(now);
      this.reportTo   = this.toIso(now);
    } else if (preset === 'week') {
      const weekday = now.getDay() || 7; // Montag=1 … Sonntag=7
      const monday = new Date(now);
      monday.setDate(now.getDate() - weekday + 1);
      this.reportFrom = this.toIso(monday);
      this.reportTo   = this.toIso(now);
    } else {
      const first = new Date(now.getFullYear(), now.getMonth(), 1);
      this.reportFrom = this.toIso(first);
      this.reportTo   = this.toIso(now);
    }

    this.loadReport();
  }

  onManualDateChange(): void {
    this.activePreset = null;
    this.loadReport();
  }

  /**
   * Native <input type="date"> öffnen den Kalender per Default nur bei Klick
   * exakt auf das kleine Icon, nicht bei Klick irgendwo im Feld. showPicker()
   * öffnet ihn bei jedem Klick — nur in Chromium unterstützt, in anderen
   * Browsern bleibt einfach das bisherige Verhalten (Icon-Klick) erhalten.
   */
  openDatePicker(event: MouseEvent): void {
    const input = event.target as HTMLInputElement;
    input.showPicker?.();
  }

  barWidth(minutes: number): number {
    return (minutes / this.maxEmployeeMinutes()) * 100;
  }

  loadLiveEntries(): void {
    const staff = this.identifiedStaff();
    if (!staff) return;

    this.liveLoading.set(true);
    this.spService.loadTimeClockLive(staff.employeeNumber).subscribe({
      next: entries => { this.liveEntries.set(entries); this.liveLoading.set(false); },
      error: () => { this.liveEntries.set([]); this.liveLoading.set(false); },
    });
  }

  loadReport(): void {
    const staff = this.identifiedStaff();
    if (!staff) return;

    this.reportLoading.set(true);
    this.spService.loadTimeClockReport(this.reportFrom, this.reportTo, staff.employeeNumber).subscribe({
      next: r => {
        this.reportSummary.set(r.summary);
        this.reportEntries.set(r.entries);
        this.reportDeleted.set(r.deletedEntries);
        // Schicht-Details offen? Mit den neuen Summen aktualisieren (z. B. nach Korrektur).
        const open = this.shiftsDetailFor();
        if (open) this.shiftsDetailFor.set(r.summary.find(s => s.employeeId === open.employeeId) ?? { ...open, minutes: 0, entryCount: 0 });
        this.reportLoading.set(false);
      },
      error: () => {
        this.reportSummary.set([]);
        this.reportEntries.set([]);
        this.reportDeleted.set([]);
        this.reportLoading.set(false);
      },
    });
  }

  openStempelPrompt(): void {
    this.timeClockMessage.set(null);
    this.stempelPromptOpen.set(true);
  }

  onStempelConfirmed(staff: VerifiedStaff & { employeeNumber: number }): void {
    this.stempelPromptOpen.set(false);
    if (this.timeClockBusy()) return;

    const openEntry = this.liveEntries().find(e => e.employeeId === staff.id);

    // Nicht eingecheckt: eindeutig, sofort einchecken — keine Wahl nötig.
    if (!openEntry) {
      this.runStempelAction(staff, this.spService.checkIn(staff.id), {
        successMessage: entry => `${staff.name} eingecheckt um ${new Date(entry.clockInAt).toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' })}`,
        conflictMessage: `${staff.name} ist bereits eingecheckt.`,
        // Beim letzten Mal vergessen auszustempeln → gleich nachfragen, solange es frisch ist.
        after: entry => { if (entry.previousNeedsReview) this.askForForgottenClockOut(staff, entry.previousNeedsReview); },
      });
      return;
    }

    // Eingecheckt: nicht eindeutig, ob Pause oder Feierabend gemeint ist —
    // Auswahl einblenden statt zu raten.
    this.pendingActionStaff.set(staff);
  }

  cancelPendingAction(): void {
    this.pendingActionStaff.set(null);
  }

  choosePauseStart(staff: VerifiedStaff & { employeeNumber: number }): void {
    this.pendingActionStaff.set(null);
    this.runStempelAction(staff, this.spService.pauseStart(staff.id), {
      successMessage: () => `${staff.name}: Pause gestartet.`,
      conflictMessage: `${staff.name} ist bereits in Pause.`,
    });
  }

  choosePauseEnd(staff: VerifiedStaff & { employeeNumber: number }): void {
    this.pendingActionStaff.set(null);
    this.runStempelAction(staff, this.spService.pauseEnd(staff.id), {
      successMessage: () => `${staff.name}: Pause beendet.`,
      conflictMessage: `${staff.name} hat gerade keine laufende Pause.`,
    });
  }

  chooseCheckOut(staff: VerifiedStaff & { employeeNumber: number }): void {
    this.pendingActionStaff.set(null);
    this.runStempelAction(staff, this.spService.checkOut(staff.id), {
      successMessage: entry => `${staff.name} ausgecheckt — Dauer: ${this.formatDuration(entry.durationMinutes)}`,
      conflictMessage: `${staff.name} ist bereits ausgecheckt.`,
    });
  }

  private runStempelAction(
    staff: VerifiedStaff & { employeeNumber: number },
    action$: ReturnType<SchichtplanungService['checkIn']>,
    messages: { successMessage: (entry: TimeClockEntry) => string; conflictMessage: string; after?: (entry: TimeClockEntry) => void },
  ): void {
    this.timeClockBusy.set(true);

    action$.subscribe({
      next: entry => {
        this.timeClockBusy.set(false);
        this.timeClockError.set(false);
        this.timeClockMessage.set(messages.successMessage(entry));
        this.loadLiveEntries();
        this.loadReport();
        messages.after?.(entry);
      },
      error: (err) => {
        this.timeClockBusy.set(false);
        this.timeClockError.set(true);
        // Der Server liefert bei 409 (z. B. "Bitte zuerst die Pause beenden")
        // schon eine passende deutsche Meldung — die bevorzugen wir vor der
        // generischen, sonst verliert der Nutzer den eigentlichen Grund.
        this.timeClockMessage.set(err?.error?.error ?? (err?.status === 409 ? messages.conflictMessage : 'Aktion fehlgeschlagen. Bitte erneut versuchen.'));
      },
    });
  }

  openManualCheckout(entry: TimeClockEntry): void {
    this.checkOutNoteInput = '';
    this.checkOutError.set(null);
    this.checkOutTarget.set(entry);
  }

  cancelManualCheckout(): void {
    this.checkOutTarget.set(null);
    this.checkOutError.set(null);
  }

  confirmManualCheckout(): void {
    const target = this.checkOutTarget();
    if (!target || this.checkOutSaving()) return;

    this.checkOutSaving.set(true);
    this.checkOutError.set(null);

    this.spService.checkOut(target.employeeId, this.checkOutNoteInput || undefined).subscribe({
      next: () => {
        this.checkOutSaving.set(false);
        this.checkOutTarget.set(null);
        this.loadLiveEntries();
        this.loadReport();
      },
      error: (err) => {
        this.checkOutSaving.set(false);
        this.checkOutError.set(
          err?.status === 409
            ? `${target.employeeName} ist bereits ausgecheckt.`
            : 'Auschecken fehlgeschlagen. Bitte erneut versuchen.',
        );
        // Bei 409 (z. B. zwischenzeitlich über einen anderen Weg ausgecheckt) die Live-Liste
        // neu laden, damit der Eintrag dort verschwindet statt mit falschem Status hängen zu bleiben.
        if (err?.status === 409) {
          this.loadLiveEntries();
        }
      },
    });
  }

  toggleManualPause(entry: TimeClockEntry): void {
    if (this.pauseToggleBusyId() === entry.id) return;
    this.pauseToggleBusyId.set(entry.id);

    const action$ = entry.onPause
      ? this.spService.pauseEnd(entry.employeeId)
      : this.spService.pauseStart(entry.employeeId);

    action$.subscribe({
      next: () => {
        this.pauseToggleBusyId.set(null);
        this.loadLiveEntries();
        this.loadReport();
      },
      error: (err) => {
        this.pauseToggleBusyId.set(null);
        this.timeClockError.set(true);
        this.timeClockMessage.set(err?.error?.error ?? 'Aktion fehlgeschlagen. Bitte erneut versuchen.');
      },
    });
  }

  /** Rein optisch: Initialen + Farbton für den Avatar (gleiche Logik wie im Schichtplan). */
  initials(name: string): string {
    return name.split(/\s+/).filter(Boolean).map(p => p[0]).join('').slice(0, 2).toUpperCase();
  }

  avatarHue(name: string): number {
    let h = 0;
    for (const ch of name) h = (h * 31 + ch.charCodeAt(0)) >>> 0;
    return h % 360;
  }

  formatDuration(minutes: number): string {
    const h = Math.floor(minutes / 60);
    const m = minutes % 60;
    return h > 0 ? `${h} Std. ${m} Min.` : `${m} Min.`;
  }

  formatDateTime(iso: string): string {
    return new Date(iso).toLocaleString('de-DE', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
  }

  /**
   * Pausen einer Schicht fürs PDF, eine pro Zeile: "12:00–12:30 (30 Min.)",
   * darunter die Summe. Fällt eine Pause auf einen anderen Kalendertag als das
   * Einchecken (Nachtschicht), steht dort zusätzlich das Datum.
   */
  formatPausesForPdf(e: TimeClockEntry): string {
    if (!e.pauses.length) return '—';

    const clockInDay = new Date(e.clockInAt).toDateString();
    const time = (iso: string): string => {
      const d = new Date(iso);
      const hm = d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' });
      return d.toDateString() === clockInDay
        ? hm
        : `${d.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit' })} ${hm}`;
    };

    const lines = e.pauses.map(p => {
      if (!p.end) return `${time(p.start)}–läuft noch`;
      const min = Math.max(0, Math.round((new Date(p.end).getTime() - new Date(p.start).getTime()) / 60_000));
      return `${time(p.start)}–${time(p.end)} (${this.formatDuration(min)})`;
    });
    if (e.pauses.length > 1) lines.push(`Gesamt: ${this.formatDuration(e.pauseMinutes)}`);
    return lines.join('\n');
  }

  downloadPdf(): void {
    const doc = new jsPDF({ orientation: 'landscape', unit: 'mm', format: 'a4' });

    doc.setFontSize(16);
    doc.setTextColor(30, 30, 30);
    doc.text('Zeiterfassung', 14, 16);

    doc.setFontSize(9);
    doc.setTextColor(120, 120, 120);
    doc.text(
      `${this.reportFrom} – ${this.reportTo}  ·  ${this.reportEntries().length} Einträge  ·  erstellt am ${new Date().toLocaleDateString('de-DE')}`,
      14, 23,
    );

    autoTable(doc, {
      startY: 28,
      head: [['Mitarbeiter', 'Eingecheckt', 'Ausgecheckt', 'Dauer', 'Pausen', 'Notiz']],
      body: this.reportEntries().map(e => [
        e.employeeName,
        this.formatDateTime(e.clockInAt),
        (e.clockOutAt ? this.formatDateTime(e.clockOutAt) : '—')
          + (e.autoClosedAt ? (e.reviewStatus === 'pending' ? '\n(automatisch beendet, ungeprüft)' : '\n(automatisch beendet, geprüft)') : ''),
        this.formatDuration(e.durationMinutes),
        this.formatPausesForPdf(e),
        e.note || '',
      ]),
      styles:     { fontSize: 9, cellPadding: 3, valign: 'top' },
      columnStyles: { 4: { cellWidth: 60 } },
      headStyles: { fillColor: [243, 244, 246], textColor: [50, 50, 50], fontStyle: 'bold' },
      alternateRowStyles: { fillColor: [250, 250, 250] },
    });

    autoTable(doc, {
      startY: (doc as unknown as { lastAutoTable: { finalY: number } }).lastAutoTable.finalY + 10,
      head: [['Zusammenfassung', 'Einträge', 'Gesamtdauer']],
      body: this.reportSummary().map(s => [s.employeeName, String(s.entryCount), this.formatDuration(s.minutes)]),
      styles:     { fontSize: 9, cellPadding: 3 },
      headStyles: { fillColor: [231, 236, 255], textColor: [50, 50, 50], fontStyle: 'bold' },
    });

    doc.save(`Zeiterfassung_${this.reportFrom}_${this.reportTo}.pdf`);
  }
}
