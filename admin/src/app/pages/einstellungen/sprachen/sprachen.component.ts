import { Component, OnInit, inject, signal } from '@angular/core';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule } from '@ngx-translate/core';
import { LanguageService, AppLang } from '../../../services/language.service';
import { TenantSettingsService, WidgetLang } from '../../../services/tenant-settings.service';

@Component({
  selector: 'app-sprachen',
  standalone: true,
  imports: [TranslateModule, MatIconModule],
  templateUrl: './sprachen.component.html',
  styleUrl: './sprachen.component.scss'
})
export class SprachenComponent implements OnInit {
  private langService    = inject(LanguageService);
  private tenantSettings = inject(TenantSettingsService);

  readonly infoOpen = signal(false);

  // ── Admin-Sprache (nur lokal für diesen Browser) ──
  current = signal<AppLang>(this.langService.current());
  saved   = signal(false);

  // ── Widget-Sprache (Tenant-Einstellung, gilt für alle Gäste) ──
  widgetLang    = signal<WidgetLang>('de');
  widgetLoading = signal(true);
  widgetSaved   = signal(false);

  ngOnInit(): void {
    this.tenantSettings.load().subscribe({
      next: s => {
        this.widgetLang.set(s.widgetLanguage ?? 'de');
        this.widgetLoading.set(false);
      },
      error: () => this.widgetLoading.set(false),
    });
  }

  select(lang: AppLang): void {
    if (this.current() === lang) return;
    this.current.set(lang);
    this.langService.use(lang);
    this.saved.set(true);
    setTimeout(() => this.saved.set(false), 2500);
  }

  selectWidget(lang: WidgetLang): void {
    if (this.widgetLang() === lang) return;
    const previous = this.widgetLang();
    this.widgetLang.set(lang);

    const snapshot = this.tenantSettings.snapshot;
    this.tenantSettings.save({ ...snapshot, widgetLanguage: lang }).subscribe({
      next: () => {
        this.widgetSaved.set(true);
        setTimeout(() => this.widgetSaved.set(false), 2500);
      },
      // Speichern fehlgeschlagen → Auswahl zurücksetzen, damit die UI nicht lügt.
      error: () => this.widgetLang.set(previous),
    });
  }
}
