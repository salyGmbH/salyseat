import { Component, OnDestroy, OnInit, computed, inject, signal } from '@angular/core';
import { NgStyle } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule } from '@ngx-translate/core';
import { Observable, catchError, of, switchMap } from 'rxjs';
import { TenantSettingsService } from '../../../services/tenant-settings.service';
import { ActingStaff, ActingStaffService } from '../../../services/acting-staff.service';
import { StaffIdCheckService } from '../../../services/staff-id-check.service';
import { GutscheineService } from '../../../services/gutscheine.service';

type FontFamilyKey = 'system' | 'modern' | 'classic' | 'serif' | 'rounded' | 'mono';
type FontSizeKey   = 'compact' | 'standard' | 'large';
type RadiusKey     = 'square' | 'soft' | 'pill';

interface FontFamilyOption { key: FontFamilyKey; label: string; stack: string; hint: string; }
interface FontSizeOption   { key: FontSizeKey;   label: string; basePx: number; hint: string; }
interface RadiusOption     { key: RadiusKey;      label: string; px: number; }

@Component({
  selector: 'app-gutschein-designer',
  standalone: true,
  imports: [NgStyle, FormsModule, MatIconModule, TranslateModule],
  templateUrl: './gutschein-designer.component.html',
  styleUrl: './gutschein-designer.component.scss',
})
export class GutscheinDesignerComponent implements OnInit, OnDestroy {
  private readonly acting = inject(ActingStaffService);
  private readonly ids    = inject(StaffIdCheckService);
  /** Hier per Mitarbeiter-ID angemeldete Person (null = niemand). */
  private ownLogin: ActingStaff | null = null;


  private readonly tenantSettings = inject(TenantSettingsService);
  private readonly gutscheine     = inject(GutscheineService);

  // ── Texte ─────────────────────────────────────────────────────────────────
  readonly title    = signal<string>('Gutschein verschenken');
  readonly subtitle = signal<string>('Freude, die bleibt.');
  readonly btnLabel = signal<string>('Jetzt kaufen');

  // ── Typografie ────────────────────────────────────────────────────────────
  readonly fontFamilyOptions: FontFamilyOption[] = [
    { key: 'system',  label: 'widget.font_system',  stack: '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif', hint: 'gutschein_designer.font_system_hint' },
    { key: 'modern',  label: 'widget.font_modern',  stack: '"Trebuchet MS", "Lucida Sans Unicode", sans-serif', hint: 'gutschein_designer.font_modern_hint' },
    { key: 'classic', label: 'widget.font_classic', stack: '"Helvetica Neue", Helvetica, Arial, sans-serif', hint: 'gutschein_designer.font_classic_hint' },
    { key: 'serif',   label: 'widget.font_serif',   stack: 'Georgia, "Times New Roman", Times, serif', hint: 'gutschein_designer.font_serif_hint' },
    { key: 'rounded', label: 'widget.font_rounded', stack: '"Avenir Next", "Avenir", "Nunito", sans-serif', hint: 'gutschein_designer.font_rounded_hint' },
    { key: 'mono',    label: 'widget.font_mono',    stack: '"SF Mono", "JetBrains Mono", Menlo, Consolas, monospace', hint: 'gutschein_designer.font_mono_hint' },
  ];

  readonly fontSizeOptions: FontSizeOption[] = [
    { key: 'compact',  label: 'gutschein_designer.size_compact',  basePx: 12, hint: 'gutschein_designer.size_compact_hint' },
    { key: 'standard', label: 'gutschein_designer.size_standard', basePx: 14, hint: 'gutschein_designer.size_standard_hint' },
    { key: 'large',    label: 'gutschein_designer.size_large',    basePx: 16, hint: 'gutschein_designer.size_large_hint' },
  ];

  readonly selectedFont     = signal<FontFamilyKey>('system');
  readonly selectedFontSize = signal<FontSizeKey>('standard');

  readonly currentFontStack = computed(() =>
    this.fontFamilyOptions.find(o => o.key === this.selectedFont())?.stack
    ?? this.fontFamilyOptions[0].stack);

  readonly currentBasePx = computed(() =>
    this.fontSizeOptions.find(o => o.key === this.selectedFontSize())?.basePx ?? 14);

  // ── Hintergrund ───────────────────────────────────────────────────────────
  readonly bgMode  = signal<'color' | 'image'>('color');
  readonly bgColor = signal<string>('#f4f5f7');
  readonly bgImage = signal<string | null>(null);

  readonly bgColorPresets: string[] = [
    '#f4f5f7', '#e1e1e1', '#fef9ef', '#fce7f3',
    '#0f172a', '#1e293b', '#1a1a2e', '#18181b',
  ];

  // ── Kachel (Gutschein-Karte) ──────────────────────────────────────────────
  /**
   * Hintergrundfarbe der Karte selbst — nicht der Fläche dahinter.
   *
   * `null` = Automatik: die Karte leitet sich wie bisher aus der
   * Hintergrundfarbe ab (Weiß auf hellem Grund, leicht aufgehelltes
   * Transparent auf dunklem). Bestehende Gutschein-Widgets behalten dadurch
   * ihr Aussehen, bis hier bewusst eine Farbe gesetzt wird.
   */
  readonly cardColor = signal<string | null>(null);

  readonly cardColorPresets: string[] = [
    '#ffffff', '#fafafa', '#f4f5f7', '#fef9ef',
    '#1e293b', '#111827', '#18181b', '#0f172a',
  ];

  /** Relative Helligkeit (0–1) eines #rrggbb-Werts; -1 wenn nicht parsebar. */
  private static luma(hex: string): number {
    const h = hex.replace('#', '');
    if (h.length !== 6) return -1;
    const r = parseInt(h.slice(0, 2), 16);
    const g = parseInt(h.slice(2, 4), 16);
    const b = parseInt(h.slice(4, 6), 16);
    return (r * 0.299 + g * 0.587 + b * 0.114) / 255;
  }

  private static isDark(hex: string): boolean {
    const l = GutscheinDesignerComponent.luma(hex);
    return l >= 0 && l < 0.5;
  }

  /** Hintergrundfläche dunkel? Bei Bild-Hintergrund zählt die Fallback-Farbe. */
  readonly bgIsDark = computed(() => GutscheinDesignerComponent.isDark(this.bgColor()));

  /**
   * Kachel dunkel? Entscheidet über Sekundärtext und Trennlinien — die stehen
   * auf der Karte, nicht auf dem Hintergrund. Ohne eigene Kachelfarbe folgt
   * die Karte dem Hintergrund, also gilt dessen Helligkeit.
   */
  readonly cardIsDark = computed(() => {
    const c = this.cardColor();
    return c ? GutscheinDesignerComponent.isDark(c) : this.bgIsDark();
  });

  setCardColor(hex: string): void { this.cardColor.set(hex); }

  /** Zurück auf Automatik. */
  resetCardColor(): void { this.cardColor.set(null); }

  /** Wert für den Farbwähler — der kennt kein "null" und braucht immer einen Hex. */
  readonly cardColorPickerValue = computed(() =>
    this.cardColor() ?? (this.bgIsDark() ? '#1e293b' : '#ffffff'));

  /** Läuft gerade ein Upload? Blendet einen Spinner in der Upload-Zone ein. */
  readonly bgUploading = signal(false);
  readonly bgUploadError = signal<string | null>(null);

  /**
   * Hintergrundbild hochladen.
   *
   * Früher wurde die Datei per FileReader in eine Base64-Data-URL verwandelt
   * und komplett in tenant.ui_settings (JSON-Spalte) geschrieben. Aus 1 MB Foto
   * wurden so ~1,4 MB Text in der Zeile — und diese Zeile geht an jede
   * Einstellungsseite im Admin sowie über den VoucherController an jeden
   * Besucher des Gutschein-Widgets. Stattdessen landet das Bild jetzt wie
   * überall sonst als Datei unter /uploads/, gespeichert wird nur der Pfad.
   */
  onBgImageSelected(event: Event): void {
    const input = event.target as HTMLInputElement;
    const file  = input.files?.[0];
    if (!file) return;

    this.bgUploadError.set(null);
    this.bgUploading.set(true);

    this.gutscheine.uploadFile(file).subscribe({
      next: (url) => {
        this.bgImage.set(url);
        this.bgMode.set('image');
        this.bgUploading.set(false);
        // Zurücksetzen, damit dieselbe Datei erneut gewählt werden kann —
        // ohne das feuert (change) beim zweiten Mal nicht.
        input.value = '';
      },
      error: (err) => {
        this.bgUploading.set(false);
        this.bgUploadError.set(err?.error?.error ?? 'Upload fehlgeschlagen. Bitte erneut versuchen.');
        input.value = '';
      },
    });
  }

  clearBgImage(): void {
    this.bgImage.set(null);
    this.bgUploadError.set(null);
    this.bgMode.set('color');
  }

  // ── Farben ────────────────────────────────────────────────────────────────
  readonly colorPrimary = signal<string>('#2563eb');
  readonly colorText    = signal<string>('#1f2937');

  readonly primaryPresets: string[] = [
    '#2563eb', '#0f172a', '#0ea5e9', '#16a34a',
    '#f59e0b', '#dc2626', '#9333ea', '#db2777',
  ];
  readonly textPresets: string[] = [
    '#1f2937', '#000000', '#111827', '#374151',
    '#6b7280', '#e1e1e1', '#f9fafb', '#e5e7eb',
  ];

  // ── Button-Form ───────────────────────────────────────────────────────────
  readonly radiusOptions: RadiusOption[] = [
    { key: 'square', label: 'gutschein_designer.radius_square', px: 4   },
    { key: 'soft',   label: 'gutschein_designer.radius_soft',   px: 10  },
    { key: 'pill',   label: 'gutschein_designer.radius_pill',   px: 999 },
  ];
  readonly selectedRadius = signal<RadiusKey>('soft');

  readonly currentRadiusPx = computed(() =>
    this.radiusOptions.find(o => o.key === this.selectedRadius())?.px ?? 10);

  // ── Demo-Beträge für Vorschau ─────────────────────────────────────────────
  readonly previewAmounts = [25, 50, 100];
  readonly previewSelected = signal<number>(50);

  // ── Computed: Vorschau-Styles ─────────────────────────────────────────────
  readonly previewBg = computed<string>(() => {
    const mode = this.bgMode();
    if (mode === 'image' && this.bgImage()) {
      return `url(${this.bgImage()}) center/cover no-repeat`;
    }
    return this.bgColor();
  });

  readonly previewStyle = computed<Record<string, string>>(() => {
    const r = this.currentRadiusPx();
    return {
      '--gc-primary':    this.colorPrimary(),
      '--gc-text':       this.colorText(),
      '--gc-font':       this.currentFontStack(),
      '--gc-base':       `${this.currentBasePx()}px`,
      '--gc-radius':     `${Math.min(r, 16)}px`,
      '--gc-radius-btn': `${r}px`,
      '--gc-surface':    this.previewSurface(),
      '--gc-border':     this.previewBorder(),
      'background':      this.previewBg(),
      'font-family':     this.currentFontStack(),
      'font-size':       `${this.currentBasePx()}px`,
    };
  });

  /**
   * Kachelfarbe der Vorschau. Die Automatik-Werte sind exakt die, die das
   * Gutschein-Widget setzt (--w-color-surface in gutschein.component.ts) —
   * die Vorschau zeigte vorher fest #e1e1e1 und wich damit vom Ergebnis ab.
   */
  readonly previewSurface = computed<string>(() =>
    this.cardColor() ?? (this.bgIsDark() ? 'rgba(255,255,255,0.08)' : '#ffffff'));

  /** Sekundärtext auf der Kachel — richtet sich nach der Kachel, nicht dem Grund. */
  readonly previewMuted = computed<string>(() =>
    this.cardIsDark() ? 'rgba(255,255,255,0.55)' : 'rgba(17,17,17,0.55)');

  /** Trennlinien und Rahmen innerhalb der Kachel. */
  readonly previewBorder = computed<string>(() =>
    this.cardIsDark() ? 'rgba(255,255,255,0.14)' : 'rgba(17,17,17,0.10)');

  // ── Speichern ─────────────────────────────────────────────────────────────
  readonly savedFlash = signal(false);
  readonly saving     = signal(false);
  /**
   * Fehlertext der letzten Speicherung. Vorher wurde ein Fehler nur
   * verschluckt — der Button sprang zurück, ohne dass klar war, ob gespeichert
   * wurde. In einer fixierten Leiste ist das besonders irreführend.
   */
  readonly saveError  = signal<string | null>(null);

  ngOnInit(): void {
    this.tenantSettings.load().subscribe(s => {
      const d = s.gutscheinDesign;
      if (!d) return;
      this.title.set(d.title);
      this.subtitle.set(d.subtitle);
      this.btnLabel.set(d.btnLabel);
      this.selectedFont.set(d.fontFamily);
      this.selectedFontSize.set(d.fontSize);
      this.bgMode.set(d.bgMode);
      this.bgColor.set(d.bgColor);
      this.bgImage.set(d.bgImage ?? null);
      // Fehlt das Feld (Design vor Einführung der Kachelfarbe gespeichert),
      // bleibt es bei der Automatik — das Widget sieht dann aus wie bisher.
      this.cardColor.set(d.cardColor ?? null);
      this.colorPrimary.set(d.colorPrimary);
      this.colorText.set(d.colorText);
      this.selectedRadius.set(d.radius);
    });
  }

  /**
   * Einmalige Migration für Designs, die noch aus der Base64-Zeit stammen:
   * steht im bgImage eine Data-URL, wird sie beim nächsten Speichern still in
   * eine echte Datei unter /uploads/ ausgelagert. Schlägt der Upload fehl,
   * wird die Data-URL wie bisher gespeichert — lieber die alte Größe als ein
   * verlorenes Hintergrundbild.
   */
  private resolvedBgImage(): Observable<string | null> {
    const img = this.bgImage();
    if (!img || !img.startsWith('data:')) return of(img);

    const [meta, b64] = img.split(',');
    const mime = meta.match(/data:([^;]+)/)?.[1] ?? 'image/png';
    const ext  = mime.split('/')[1]?.replace('jpeg', 'jpg') ?? 'png';

    let file: File;
    try {
      const bin   = atob(b64);
      const bytes = new Uint8Array(bin.length);
      for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
      file = new File([bytes], `gutschein-hintergrund.${ext}`, { type: mime });
    } catch {
      return of(img);
    }

    return this.gutscheine.uploadFile(file).pipe(
      switchMap(url => {
        this.bgImage.set(url);
        return of<string | null>(url);
      }),
      // Kein Abbruch: die Migration ist Beiwerk, das Speichern des Designs
      // ist die eigentliche Aktion des Nutzers.
      catchError(() => of<string | null>(img)),
    );
  }

  /** Gutschein-Design = Gäste-Kommunikation: Speichern fragt nach der Mitarbeiter-ID, das Backend prüft das Recht. */
  save(): void {
    this.saveError.set(null);
    this.ids.identify('Gutschein-Design', 'settings', p => { this.ownLogin = p; this.doSave(); });
  }

  ngOnDestroy(): void {
    // Nur die eigene Anmeldung löschen — nicht die, die settingsEntryGuard beim
    // Wechsel in die Einstellungen schon gesetzt hat (s. ActingStaffService.clear).
    this.acting.clear('settings', this.ownLogin);
  }

  private doSave(): void {
    this.saving.set(true);
    this.saveError.set(null);
    this.resolvedBgImage().pipe(
      switchMap(bgImage => this.tenantSettings.save({
        ...this.tenantSettings.snapshot,
        gutscheinDesign: {
          title:        this.title(),
          subtitle:     this.subtitle(),
          btnLabel:     this.btnLabel(),
          fontFamily:   this.selectedFont(),
          fontSize:     this.selectedFontSize(),
          bgMode:       this.bgMode(),
          bgColor:      this.bgColor(),
          bgImage,
          cardColor:    this.cardColor(),
          colorPrimary: this.colorPrimary(),
          colorText:    this.colorText(),
          radius:       this.selectedRadius(),
        },
      })),
    ).subscribe({
      next: () => {
        this.saving.set(false);
        this.savedFlash.set(true);
        setTimeout(() => this.savedFlash.set(false), 1800);
      },
      error: (err) => {
        this.saving.set(false);
        this.saveError.set(err?.error?.error ?? 'Speichern fehlgeschlagen. Bitte erneut versuchen.');
      },
    });
  }

  reset(): void {
    this.saveError.set(null);
    this.title.set('Gutschein verschenken');
    this.subtitle.set('Freude, die bleibt.');
    this.btnLabel.set('Jetzt kaufen');
    this.selectedFont.set('system');
    this.selectedFontSize.set('standard');
    this.bgMode.set('color');
    this.bgColor.set('#f4f5f7');
    this.bgImage.set(null);
    this.cardColor.set(null);
    this.colorPrimary.set('#2563eb');
    this.colorText.set('#1f2937');
    this.selectedRadius.set('soft');
    this.previewSelected.set(50);
  }
}
