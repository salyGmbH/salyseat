import { Component, EventEmitter, Output, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { GuestImportField, GuestImportResult, GuestsService } from '../../../../services/guests.service';

type Step = 'upload' | 'preview' | 'done';

/**
 * Gäste-Import aus CSV (Kunden → Importieren).
 *
 * Ablauf: Datei wählen → Vorschau (Backend prüft im Probelauf, dieselbe Logik
 * wie beim echten Import) → Zuordnung ggf. korrigieren → importieren.
 * Jede Änderung an Zuordnung/Einwilligung startet einen neuen Probelauf, damit
 * die angezeigten Zahlen immer zum tatsächlichen Ergebnis passen.
 *
 * Die Rechteprüfung (Konto) passiert vor dem Öffnen in KundenComponent und
 * serverseitig (#[RequiresStaffPermission]).
 */
@Component({
  selector: 'app-kunden-import',
  standalone: true,
  imports: [FormsModule, MatIconModule, TranslateModule],
  templateUrl: './kunden-import.component.html',
  styleUrl: './kunden-import.component.scss',
})
export class KundenImportComponent {
  private readonly guests    = inject(GuestsService);
  private readonly translate = inject(TranslateService);

  @Output() closed   = new EventEmitter<void>();
  /** Nach erfolgreichem Import — Liste neu laden. */
  @Output() imported = new EventEmitter<void>();

  readonly fields: { value: GuestImportField; label: string }[] = [
    { value: 'email',             label: 'kunden_import.f_email' },
    { value: 'name',              label: 'kunden_import.f_name' },
    { value: 'first_name',        label: 'kunden_import.f_first_name' },
    { value: 'last_name',         label: 'kunden_import.f_last_name' },
    { value: 'phone',             label: 'kunden_import.f_phone' },
    { value: 'birthday',          label: 'kunden_import.f_birthday' },
    { value: 'wedding_date',      label: 'kunden_import.f_wedding_date' },
    { value: 'allergies',         label: 'kunden_import.f_allergies' },
    { value: 'internal_notes',    label: 'kunden_import.f_internal_notes' },
    { value: 'gasttypen',         label: 'kunden_import.f_gasttypen' },
    { value: 'hinweise',          label: 'kunden_import.f_hinweise' },
    { value: 'marketing_consent', label: 'kunden_import.f_marketing_consent' },
  ];

  readonly step     = signal<Step>('upload');
  readonly file     = signal<File | null>(null);
  readonly headers  = signal<string[]>([]);
  readonly mapping  = signal<Record<string, GuestImportField>>({});
  readonly result   = signal<GuestImportResult | null>(null);
  readonly consent  = signal(false);
  readonly busy     = signal(false);
  readonly error    = signal<string | null>(null);
  readonly dragOver = signal(false);
  readonly showAllMessages = signal(false);

  readonly hasEmail = computed(() => Object.values(this.mapping()).includes('email'));
  readonly importable = computed(() => {
    const r = this.result();
    return !!r && this.hasEmail() && (r.created + r.updated) > 0;
  });

  // ── Datei ──────────────────────────────────────────────────────────────

  onFileInput(ev: Event): void {
    const input = ev.target as HTMLInputElement;
    const f = input.files?.[0];
    input.value = '';   // gleiche Datei erneut wählbar
    if (f) this.useFile(f);
  }

  onDrop(ev: DragEvent): void {
    ev.preventDefault();
    this.dragOver.set(false);
    const f = ev.dataTransfer?.files?.[0];
    if (f) this.useFile(f);
  }

  private useFile(f: File): void {
    this.error.set(null);
    if (!/\.(csv|txt)$/i.test(f.name)) {
      this.error.set(this.translate.instant('kunden_import.err_type'));
      return;
    }
    if (f.size > 5 * 1024 * 1024) {
      this.error.set(this.translate.instant('kunden_import.err_size'));
      return;
    }
    this.file.set(f);
    this.mapping.set({});
    this.consent.set(false);
    this.preview(true);
  }

  // ── Zuordnung / Vorschau ───────────────────────────────────────────────

  fieldOf(index: number): GuestImportField | '' {
    return this.mapping()[String(index)] ?? '';
  }

  setField(index: number, field: GuestImportField | ''): void {
    const next = { ...this.mapping() };
    // Ein Feld nur einer Spalte: alte Zuordnung desselben Felds lösen
    for (const k of Object.keys(next)) if (next[k] === field) delete next[k];
    if (field) next[String(index)] = field; else delete next[String(index)];
    this.mapping.set(next);
    this.preview(false);
  }

  setConsent(v: boolean): void {
    this.consent.set(v);
    if (this.hasEmail()) this.preview(false);
  }

  /** Probelauf. auto = Zuordnung vom Backend erkennen lassen (erste Vorschau). */
  private preview(auto: boolean): void {
    const f = this.file();
    if (!f) return;
    if (!auto && !this.hasEmail()) {
      this.result.set(null);
      return;
    }
    this.busy.set(true);
    this.error.set(null);
    this.guests.importCsv(f, { dryRun: true, mapping: auto ? undefined : this.mapping(), marketingConsent: this.consent() }).subscribe({
      next: res => {
        this.busy.set(false);
        this.headers.set(res.headers);
        this.mapping.set({ ...res.mapping });
        this.result.set(res.result);
        this.step.set('preview');
      },
      error: err => {
        this.busy.set(false);
        this.error.set(err?.error?.error ?? this.translate.instant('kunden_import.err_generic'));
      },
    });
  }

  runImport(): void {
    const f = this.file();
    if (!f || !this.importable() || this.busy()) return;
    this.busy.set(true);
    this.error.set(null);
    this.guests.importCsv(f, { dryRun: false, mapping: this.mapping(), marketingConsent: this.consent() }).subscribe({
      next: res => {
        this.busy.set(false);
        this.result.set(res.result);
        this.step.set('done');
        this.imported.emit();
      },
      error: err => {
        this.busy.set(false);
        this.error.set(err?.error?.error ?? this.translate.instant('kunden_import.err_generic'));
      },
    });
  }

  restart(): void {
    this.step.set('upload');
    this.file.set(null);
    this.headers.set([]);
    this.mapping.set({});
    this.result.set(null);
    this.consent.set(false);
    this.error.set(null);
  }

  /** Zeilen mit Meldungen, Fehler zuerst. */
  readonly messages = computed(() => {
    const r = this.result();
    if (!r) return [];
    return [
      ...r.errors.map(m => ({ ...m, kind: 'error' as const })),
      ...r.warnings.map(m => ({ ...m, kind: 'warn' as const })),
    ];
  });

  // ── Vorlage ────────────────────────────────────────────────────────────

  /**
   * Vorlage im Format, das deutsches Excel direkt öffnet: Semikolon, UTF-8 mit
   * BOM (sonst zeigt Excel Umlaute falsch an).
   */
  downloadTemplate(): void {
    const rows = [
      ['E-Mail', 'Vorname', 'Nachname', 'Telefon', 'Geburtstag', 'Hochzeitstag', 'Allergien', 'Notiz', 'Gasttypen', 'Hinweise', 'Werbeeinwilligung'],
      ['max.mustermann@beispiel.de', 'Max', 'Mustermann', '0170 1234567', '15.03.1985', '', 'Nüsse', 'Mag den Fenstertisch', 'Stammgast', '', 'ja'],
      ['erika@beispiel.de', '', '', '', '', '', '', '', '', '', ''],
    ];
    const csv = '﻿' + rows.map(r => r.map(c => /[;"\n]/.test(c) ? `"${c.replace(/"/g, '""')}"` : c).join(';')).join('\r\n');
    const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }));
    const a = document.createElement('a');
    a.href = url;
    a.download = 'Kunden-Import-Vorlage.csv';
    a.click();
    URL.revokeObjectURL(url);
  }

  close(): void {
    if (this.busy()) return;
    this.closed.emit();
  }
}
