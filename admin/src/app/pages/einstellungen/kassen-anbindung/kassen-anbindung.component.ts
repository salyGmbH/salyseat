import { Component, OnInit, inject, signal } from '@angular/core';
import { DatePipe } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { PosConfig, PosConfigInput, PosService, PosSyncStatus } from '../../../services/pos.service';

/**
 * Kassenschnittstelle (Add-on "pos"): Zugangsdaten, Verbindungstest, Status des
 * Hintergrund-Abrufs. Die Kasse wird nur gelesen (Belege → Umsatz im Dashboard).
 * Aufbau bewusst wie pms-anbindung (gleiche Styles, s. styleUrls).
 */
@Component({
  selector: 'app-kassen-anbindung',
  standalone: true,
  imports: [DatePipe, FormsModule, MatIconModule, TranslateModule],
  templateUrl: './kassen-anbindung.component.html',
  // PMS-Styles wiederverwenden, damit beide Integrationsseiten gleich aussehen
  // und Änderungen dort automatisch hier mitkommen.
  styleUrls: ['../pms-anbindung/pms-anbindung.component.scss', './kassen-anbindung.component.scss'],
})
export class KassenAnbindungComponent implements OnInit {
  private readonly pos       = inject(PosService);
  private readonly translate = inject(TranslateService);

  provider    = signal<string>('speedy');
  accountName = signal('');
  // Secrets: Felder bleiben leer, das Backend liefert sie nie zurück. Nur was
  // hier neu eingetippt wird, geht beim Speichern mit (sonst bleibt der alte Wert).
  password    = signal('');
  apiKey      = signal('');

  config  = signal<PosConfig | null>(null);
  saving  = signal(false);
  saved   = signal(false);
  error   = signal<string | null>(null);

  testing    = signal(false);
  testOk     = signal<boolean | null>(null);
  testError  = signal<string | null>(null);
  syncStatus = signal<PosSyncStatus | null>(null);

  ngOnInit(): void {
    this.pos.getConfig().subscribe({
      next: cfg => {
        this.apply(cfg);
        if (cfg.provider) this.loadStatus();
      },
    });
  }

  loadStatus(): void {
    // Status ist reine Anzeige — Fehler ignorieren, Seite funktioniert ohne.
    this.pos.status().subscribe({ next: s => this.syncStatus.set(s), error: () => {} });
  }

  testConnection(): void {
    this.testing.set(true);
    this.testOk.set(null);
    this.testError.set(null);
    this.pos.test().subscribe({
      next: r => {
        this.testing.set(false);
        this.testOk.set(r.ok);
        this.testError.set(r.ok ? null : (r.error ?? this.translate.instant('pos.test_failed')));
        // Erfolgreicher Test hebt eine Auth-Pause auf → Status neu laden.
        this.loadStatus();
      },
      error: err => {
        this.testing.set(false);
        this.testOk.set(false);
        // 429 (zu viele Tests) / 422 (nicht vollständig) liefern eine fachliche Meldung
        this.testError.set(err?.error?.error ?? this.translate.instant('pos.test_failed'));
      },
    });
  }

  private apply(cfg: PosConfig): void {
    this.config.set(cfg);
    if (cfg.provider) this.provider.set(cfg.provider);
    this.accountName.set(cfg.accountName ?? '');
    this.password.set('');
    this.apiKey.set('');
  }

  save(): void {
    this.saving.set(true);
    this.saved.set(false);
    this.error.set(null);

    const input: PosConfigInput = {
      provider:    this.provider(),
      accountName: this.accountName().trim(),
    };
    if (this.password() !== '')      input.accountPassword = this.password();
    if (this.apiKey().trim() !== '') input.apiKey          = this.apiKey().trim();

    this.pos.saveConfig(input).subscribe({
      next: cfg => {
        this.apply(cfg);
        this.testOk.set(null);
        this.loadStatus();
        this.saving.set(false);
        this.saved.set(true);
        setTimeout(() => this.saved.set(false), 3000);
      },
      error: err => {
        this.saving.set(false);
        // 422 = fachliche Meldung vom Backend (z. B. Kontoname keine E-Mail)
        this.error.set(err?.error?.error ?? this.translate.instant('pos.error_save'));
      },
    });
  }

  disconnect(): void {
    if (!confirm(this.translate.instant('pos.disconnect_confirm'))) return;
    this.pos.saveConfig({ provider: '' }).subscribe({
      next: cfg => {
        this.apply(cfg);
        this.provider.set('speedy');
        this.syncStatus.set(null);
        this.testOk.set(null);
        this.saved.set(true);
        setTimeout(() => this.saved.set(false), 2500);
      },
      error: () => this.error.set(this.translate.instant('pos.error_save')),
    });
  }
}
