import { Component, OnInit, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule, TranslateService } from '@ngx-translate/core';

import { ThemeMode, ThemeService } from '../../../services/theme.service';
import { BankDetails, TenantSettingsService } from '../../../services/tenant-settings.service';

/** Prüft eine IBAN per ISO-7064-Mod-97-10-Prüfsumme (Tippfehler-Schutz vor dem Speichern). */
function isValidIban(raw: string): boolean {
  const iban = raw.replace(/\s+/g, '').toUpperCase();
  if (!/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/.test(iban)) return false;
  const rearranged = iban.slice(4) + iban.slice(0, 4);
  const numeric = rearranged.replace(/[A-Z]/g, ch => (ch.charCodeAt(0) - 55).toString());
  let remainder = numeric;
  while (remainder.length > 9) {
    const chunk = remainder.slice(0, 9);
    remainder = (parseInt(chunk, 10) % 97).toString() + remainder.slice(chunk.length);
  }
  return parseInt(remainder, 10) % 97 === 1;
}

type ModuleItem = {
  name: string;
  description: string;
  icon: string;
  active: boolean;
};

@Component({
  selector: 'app-allgemein',
  standalone: true,
  imports: [
    CommonModule,
    FormsModule,
    MatIconModule,
    TranslateModule,
  ],
  templateUrl: './allgemein.component.html',
  styleUrl: './allgemein.component.scss'
})
export class AllgemeinComponent implements OnInit {

  private readonly tenantSettings = inject(TenantSettingsService);
  private readonly translate      = inject(TranslateService);

  ngOnInit(): void {
    this.tenantSettings.load().subscribe(s => {
      const bd = s.bankDetails;
      this.kontoinhaber.set(bd?.kontoinhaber ?? '');
      this.iban.set(bd?.iban ?? '');
      this.bic.set(bd?.bic ?? '');
      this.sepaMandatErteilt.set(bd?.sepaMandatErteilt ?? false);
      this.sepaMandatDatum.set(bd?.sepaMandatDatum ?? null);
    });
  }

  // =========================
  // THEME
  // =========================
  private readonly themeService = inject(ThemeService);

  readonly theme     = this.themeService.mode;
  readonly effective = this.themeService.effective;

  themeInfo  = signal(false);
  themeSaved = signal(false);

  // =========================
  // KONTODATEN (SEPA-Lastschrift für die Abo-Gebühr)
  // =========================
  bankInfo   = signal(false);
  kontoinhaber       = signal('');
  iban               = signal('');
  bic                = signal('');
  sepaMandatErteilt  = signal(false);
  sepaMandatDatum    = signal<string | null>(null);

  bankSaving = signal(false);
  bankSaved  = signal(false);
  bankError  = signal<string | null>(null);

  /** Live-Validierung fürs Template — leer ist "noch nicht eingegeben", kein Fehler. */
  readonly ibanInvalid = () => {
    const v = this.iban().trim();
    return v.length > 0 && !isValidIban(v);
  };

  readonly mandatDisabled = () =>
    !this.kontoinhaber().trim() || !this.iban().trim() || this.ibanInvalid();

  toggleMandat(): void {
    if (this.sepaMandatErteilt()) {
      // Widerruf — Datum bleibt zur Nachvollziehbarkeit NICHT stehen, wird bei erneuter Erteilung neu gesetzt.
      this.sepaMandatErteilt.set(false);
      return;
    }
    if (this.mandatDisabled()) return;
    this.sepaMandatErteilt.set(true);
    this.sepaMandatDatum.set(new Date().toISOString().slice(0, 10));
  }

  saveBankDetails(): void {
    const ibanTrimmed = this.iban().trim().toUpperCase();
    if (ibanTrimmed && !isValidIban(ibanTrimmed)) {
      this.bankError.set(this.translate.instant('allgemein.bank_iban_invalid'));
      return;
    }

    this.bankSaving.set(true);
    this.bankError.set(null);

    const bankDetails: BankDetails = {
      kontoinhaber: this.kontoinhaber().trim(),
      iban:         ibanTrimmed,
      bic:          this.bic().trim() || undefined,
      sepaMandatErteilt: this.sepaMandatErteilt(),
      sepaMandatDatum:   this.sepaMandatDatum(),
    };

    const current = this.tenantSettings.snapshot ?? {};
    this.tenantSettings.save({ ...current, bankDetails }).subscribe({
      next: () => {
        this.bankSaving.set(false);
        this.bankSaved.set(true);
        setTimeout(() => this.bankSaved.set(false), 2000);
      },
      error: () => {
        this.bankSaving.set(false);
        this.bankError.set(this.translate.instant('allgemein.bank_save_error'));
      },
    });
  }

  // =========================
  // MODULE
  // =========================
  modules = signal<ModuleItem[]>([
    {
      name: 'Gutschein Modul',
      description: 'Rabatte & Gutscheincodes verwalten',
      icon: 'local_offer',
      active: true
    },
    {
      name: 'Raum Vermietung',
      description: 'Tische & Räume flexibel verwalten',
      icon: 'table_restaurant',
      active: true
    },
    {
      name: 'Ticket System',
      description: 'Support & Anfrage System',
      icon: 'confirmation_number',
      active: true
    },
    {
      name: 'Frühstücksliste',
      description: 'Morgenservice & Planung',
      icon: 'free_breakfast',
      active: false
    },
    {
      name: 'Schichtplan',
      description: 'Mitarbeiter & Schichtplanung',
      icon: 'schedule',
      active: true
    }
  ]);

  // =========================
  // ACTIONS
  // =========================
  setTheme(mode: ThemeMode): void {
    this.themeService.setMode(mode);
  }

  toggleThemeInfo(): void {
    this.themeInfo.update(v => !v);
  }

  toggleModule(index: number): void {
    this.modules.update(list => {
      const updated = [...list];
      updated[index] = {
        ...updated[index],
        active: !updated[index].active
      };
      return updated;
    });
  }

  saveTheme(): void {
    const current = this.tenantSettings.snapshot ?? {};
    this.tenantSettings.save({ ...current, themeMode: this.theme() }).subscribe({
      next: () => { this.themeSaved.set(true); setTimeout(() => this.themeSaved.set(false), 2000); },
      error: () => {},
    });
  }
}
