import { Component, EventEmitter, HostListener, Input, OnInit, Output, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { DatevExportService, DatevPreview, DatevSettings } from '../../../services/datev-export.service';

/**
 * DATEV-Export der Zeiterfassung: Stammdaten (Berater-/Mandantennummer, Lohnart,
 * Personalnummern) pflegen, Monat wählen, Vorschau prüfen, LODAS-Datei laden.
 * Die Vorschau nutzt serverseitig exakt dieselbe Berechnung wie der Download —
 * was hier steht, steht auch in der Datei.
 */
@Component({
  selector: 'app-datev-export-dialog',
  standalone: true,
  imports: [CommonModule, FormsModule, MatIconModule, TranslateModule],
  templateUrl: './datev-export-dialog.component.html',
  styleUrl: './datev-export-dialog.component.scss',
})
export class DatevExportDialogComponent implements OnInit {
  private readonly datev     = inject(DatevExportService);
  private readonly translate = inject(TranslateService);

  /** Wie weit man zurückblättern kann — deckt ein Jahr Nachkorrekturen großzügig ab. */
  private static readonly MONTHS_BACK = 24;

  /** Mitarbeiter-Nummer der Person, die die Zeiterfassung geöffnet hat. */
  @Input({ required: true }) employeeNumber!: number;
  @Output() closed = new EventEmitter<void>();

  month = DatevExportDialogComponent.previousMonth();
  readonly monthOptions = this.buildMonthOptions();

  readonly settings        = signal<DatevSettings | null>(null);
  readonly settingsLoading = signal(true);
  readonly settingsOpen    = signal(false);
  readonly settingsSaving  = signal(false);
  readonly settingsError   = signal<string | null>(null);
  readonly settingsSaved   = signal(false);

  readonly preview        = signal<DatevPreview | null>(null);
  readonly previewLoading = signal(false);
  readonly previewError   = signal<string | null>(null);

  readonly downloading   = signal(false);
  readonly downloadError = signal<string | null>(null);

  // Formularwerte getrennt vom geladenen Stand, damit "Abbrechen" nichts verändert.
  form: Omit<DatevSettings, 'canEdit'> = { beraterNr: '', mandantenNr: '', lohnartStunden: '', employees: [] };

  @HostListener('document:keydown.escape')
  onEsc(): void {
    this.close();
  }

  ngOnInit(): void {
    this.loadSettings();
    this.loadPreview();
  }

  close(): void {
    this.closed.emit();
  }

  private static previousMonth(): string {
    const d = new Date();
    d.setDate(1);
    d.setMonth(d.getMonth() - 1);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
  }

  private buildMonthOptions(): { value: string; label: string; current: boolean }[] {
    const locale = this.translate.currentLang === 'en' ? 'en-GB' : 'de-DE';
    const now    = new Date();
    const result: { value: string; label: string; current: boolean }[] = [];

    for (let i = 0; i <= DatevExportDialogComponent.MONTHS_BACK; i++) {
      const d = new Date(now.getFullYear(), now.getMonth() - i, 1);
      const label = d.toLocaleDateString(locale, { month: 'long', year: 'numeric' });
      result.push({
        value:   `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`,
        label:   label.charAt(0).toUpperCase() + label.slice(1),
        current: i === 0,
      });
    }
    return result;
  }

  /** -1 = Vormonat, +1 = Folgemonat. Liste ist absteigend sortiert, daher Index umgekehrt. */
  canStep(direction: -1 | 1): boolean {
    const idx = this.monthOptions.findIndex(o => o.value === this.month);
    const target = idx - direction;
    return idx !== -1 && target >= 0 && target < this.monthOptions.length;
  }

  stepMonth(direction: -1 | 1): void {
    if (!this.canStep(direction)) return;
    const idx = this.monthOptions.findIndex(o => o.value === this.month);
    this.month = this.monthOptions[idx - direction].value;
    this.loadPreview();
  }

  loadSettings(): void {
    this.settingsLoading.set(true);
    this.datev.loadSettings(this.employeeNumber).subscribe({
      next: s => {
        this.applySettings(s);
        this.settingsLoading.set(false);
        // Noch nichts eingerichtet → Stammdaten direkt aufklappen.
        if (!s.beraterNr || !s.mandantenNr || !s.lohnartStunden) this.settingsOpen.set(true);
      },
      error: err => {
        this.settingsLoading.set(false);
        this.settingsError.set(err?.error?.error ?? 'Stammdaten konnten nicht geladen werden.');
      },
    });
  }

  private applySettings(s: DatevSettings): void {
    this.settings.set(s);
    this.form = {
      beraterNr:      s.beraterNr,
      mandantenNr:    s.mandantenNr,
      lohnartStunden: s.lohnartStunden,
      employees:      s.employees.map(e => ({ ...e })),
    };
  }

  saveSettings(): void {
    if (this.settingsSaving()) return;
    this.settingsSaving.set(true);
    this.settingsError.set(null);
    this.settingsSaved.set(false);

    this.datev.saveSettings(this.employeeNumber, this.form).subscribe({
      next: s => {
        this.applySettings(s);
        this.settingsSaving.set(false);
        this.settingsSaved.set(true);
        this.loadPreview();
      },
      error: err => {
        this.settingsSaving.set(false);
        this.settingsError.set(err?.error?.error ?? 'Speichern fehlgeschlagen. Bitte erneut versuchen.');
      },
    });
  }

  resetSettingsForm(): void {
    const s = this.settings();
    if (s) this.applySettings(s);
    this.settingsError.set(null);
  }

  loadPreview(): void {
    if (!this.month) return;
    this.previewLoading.set(true);
    this.previewError.set(null);
    this.downloadError.set(null);

    this.datev.preview(this.month, this.employeeNumber).subscribe({
      next: p => { this.preview.set(p); this.previewLoading.set(false); },
      error: err => {
        this.preview.set(null);
        this.previewLoading.set(false);
        this.previewError.set(err?.error?.error ?? 'Vorschau konnte nicht geladen werden.');
      },
    });
  }

  download(): void {
    if (this.downloading() || !this.preview()?.exportable) return;
    this.downloading.set(true);
    this.downloadError.set(null);

    this.datev.download(this.month, this.employeeNumber).subscribe({
      next: ({ blob, fileName }) => {
        this.downloading.set(false);
        const url = URL.createObjectURL(blob);
        const a   = document.createElement('a');
        a.href     = url;
        a.download = fileName;
        a.click();
        URL.revokeObjectURL(url);
      },
      error: err => {
        this.downloading.set(false);
        this.downloadError.set(err?.error?.error ?? 'Download fehlgeschlagen. Bitte erneut versuchen.');
        // Zwischen Vorschau und Download kann sich etwas geändert haben
        // (z. B. jemand hat eingecheckt) — Vorschau aktualisieren.
        this.loadPreview();
      },
    });
  }

  /** Stunden im deutschen Format mit 2 Nachkommastellen — genau wie in der Datei. */
  formatHours(hours: number): string {
    return hours.toLocaleString('de-DE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }

  formatMinutes(minutes: number): string {
    const h = Math.floor(minutes / 60);
    const m = minutes % 60;
    return `${h}:${String(m).padStart(2, '0')}`;
  }
}
