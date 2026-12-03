import { Component, EventEmitter, HostListener, Input, OnChanges, Output, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatIconModule } from '@angular/material/icon';
import { PreorderMenuSection, PreorderMenuService } from '../../services/preorder-menu.service';
import { ConfigItem, TenantSettingsService } from '../../services/tenant-settings.service';

/**
 * Gerichteliste für die Essenswünsche pflegen — für Restaurants, die ihre Karte
 * als eigene PDF haben. Ablauf: PDF hochladen → Server liest sie lokal aus
 * (Text oder OCR) und schlägt Gerichte vor → Inhaber prüft/korrigiert → Speichern.
 * Alternativ komplett manuell erfassen.
 * Der Gast sieht im Widget dieselbe Darstellung wie bei der Editor-Speisekarte.
 */
@Component({
  selector: 'app-preorder-menu-editor',
  standalone: true,
  imports: [FormsModule, MatIconModule],
  templateUrl: './preorder-menu-editor.component.html',
  styleUrl: './preorder-menu-editor.component.scss',
})
export class PreorderMenuEditorComponent implements OnChanges {
  private readonly api = inject(PreorderMenuService);
  private readonly tenantSettings = inject(TenantSettingsService);

  @Input() open = false;
  /** Liefert die Anzahl gespeicherter Gerichte (für die Anzeige in den Einstellungen). */
  @Output() closed = new EventEmitter<number | null>();

  readonly sections        = signal<PreorderMenuSection[]>([]);
  readonly loading         = signal(false);
  readonly importing       = signal(false);
  readonly saving          = signal(false);
  readonly error           = signal<string | null>(null);
  readonly importAvailable = signal(true);
  /** true nach einem Import, bis gespeichert wurde — zeigt den Prüf-Hinweis. */
  readonly fromImport      = signal(false);
  readonly dirty           = signal(false);

  /** Allergen-Liste des Restaurants (Einstellungen → Allergene) — beim Öffnen geladen. */
  readonly allergens = signal<ConfigItem[]>([]);
  readonly dishCount = computed(() => this.sections().reduce((n, s) => n + s.gerichte.length, 0));
  /** Eingeklappte Rubriken (Index) — bei langen Karten übersichtlicher. */
  readonly collapsed = signal<Set<number>>(new Set());
  /** PDF wird gerade über die Ablagefläche gezogen. */
  readonly dragOver  = signal(false);

  ngOnChanges(): void {
    if (!this.open) return;
    // Settings-Snapshot ist evtl. noch leer (Seite direkt aufgerufen) → frisch laden.
    this.tenantSettings.load().subscribe(st => this.allergens.set(st.allergene ?? []));
    this.loading.set(true);
    this.error.set(null);
    this.fromImport.set(false);
    this.dirty.set(false);
    this.api.load().subscribe({
      next: st => {
        this.sections.set(structuredClone(st.sections ?? []));
        this.importAvailable.set(st.importAvailable);
        this.loading.set(false);
      },
      error: err => {
        this.error.set(err?.error?.error ?? 'Gerichteliste konnte nicht geladen werden.');
        this.loading.set(false);
      },
    });
  }

  @HostListener('document:keydown.escape')
  onEsc(): void {
    if (this.open && !this.importing() && !this.saving()) this.close();
  }

  close(saved: number | null = null): void {
    if (saved === null && this.dirty() && !confirm('Ungespeicherte Änderungen verwerfen?')) return;
    this.closed.emit(saved);
  }

  // ── PDF-Import ────────────────────────────────────────────────────────────
  onPdfSelected(event: Event): void {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';               // dieselbe Datei erneut wählbar
    if (file) this.importFile(file);
  }

  // Drag & Drop auf die Ablagefläche
  onDragOver(e: DragEvent): void {
    if (this.importing() || !this.importAvailable()) return;
    e.preventDefault();
    this.dragOver.set(true);
  }

  onDragLeave(): void { this.dragOver.set(false); }

  onDrop(e: DragEvent): void {
    e.preventDefault();
    this.dragOver.set(false);
    if (this.importing() || !this.importAvailable()) return;
    const file = e.dataTransfer?.files?.[0];
    if (!file) return;
    if (!/\.pdf$/i.test(file.name) && file.type !== 'application/pdf') {
      this.error.set('Bitte eine PDF-Datei ablegen.');
      return;
    }
    this.importFile(file);
  }

  private importFile(file: File): void {
    if (this.dishCount() > 0 && !confirm('Der Import ersetzt die aktuelle Liste (erst beim Speichern endgültig). Fortfahren?')) return;

    this.importing.set(true);
    this.error.set(null);
    this.api.import(file).subscribe({
      next: res => {
        this.sections.set(res.sections);
        this.collapsed.set(new Set());
        this.fromImport.set(true);
        this.dirty.set(true);
        this.importing.set(false);
        if (!res.sections.length) {
          this.error.set('In der PDF wurden keine Gerichte erkannt. Bitte die Gerichte manuell erfassen.');
        }
      },
      error: err => {
        this.importing.set(false);
        this.error.set(err?.error?.error ?? 'Der Import ist fehlgeschlagen.');
      },
    });
  }

  // ── Bearbeiten ───────────────────────────────────────────────────────────
  private mutate(fn: (s: PreorderMenuSection[]) => void): void {
    const next = structuredClone(this.sections());
    fn(next);
    this.sections.set(next);
    this.dirty.set(true);
  }

  touch(): void { this.dirty.set(true); }

  addSection(): void {
    this.mutate(s => s.push({ title: '', gerichte: [{ name: '', description: '', price: '', allergene: [] }] }));
  }

  /** "+ Gericht" klappt eine eingeklappte Rubrik auf, damit das neue Feld sichtbar ist. */
  addDishAndOpen(si: number): void {
    this.collapsed.update(set => { const n = new Set(set); n.delete(si); return n; });
    this.addDish(si);
  }

  removeSection(si: number): void {
    const n = this.sections()[si]?.gerichte.length ?? 0;
    if (n > 0 && !confirm(`Rubrik mit ${n} ${n === 1 ? 'Gericht' : 'Gerichten'} entfernen?`)) return;
    this.mutate(s => s.splice(si, 1));
    this.collapsed.set(new Set());
  }

  toggleSection(si: number): void {
    this.collapsed.update(set => {
      const next = new Set(set);
      next.has(si) ? next.delete(si) : next.add(si);
      return next;
    });
  }

  isCollapsed(si: number): boolean { return this.collapsed().has(si); }

  sectionCheckCount(si: number): number {
    return (this.sections()[si]?.gerichte ?? []).filter(d => this.needsCheck(d) !== null).length;
  }

  addDish(si: number): void {
    this.mutate(s => s[si].gerichte.push({ name: '', description: '', price: '', allergene: [] }));
  }

  removeDish(si: number, di: number): void {
    this.mutate(s => s[si].gerichte.splice(di, 1));
  }

  addAllergen(si: number, di: number, key: string): void {
    if (!key) return;
    this.mutate(s => {
      const d = s[si].gerichte[di];
      if (!d.allergene.includes(key)) d.allergene.push(key);
    });
  }

  removeAllergen(si: number, di: number, key: string): void {
    this.mutate(s => {
      const d = s[si].gerichte[di];
      d.allergene = d.allergene.filter(a => a !== key);
    });
  }

  /** Muss MenuTextParser::UNKNOWN_NAME (Backend) entsprechen. */
  readonly unknownName = 'Gericht (Name nicht erkannt)';

  /** Nach einem Import: Name nicht erkannt oder Preis fehlt → beim Prüfen hervorheben. */
  needsCheck(d: { name: string; price: string }): string | null {
    if (!this.fromImport()) return null;
    if (!d.name.trim() || d.name === this.unknownName) return 'Name nicht erkannt – bitte eintragen';
    if (!d.price.trim()) return 'Preis nicht erkannt – bitte prüfen';
    return null;
  }

  readonly checkCount = computed(() =>
    this.sections().reduce((n, s) => n + s.gerichte.filter(d => this.needsCheck(d) !== null).length, 0)
  );

  allergenLabel(key: string): string {
    return this.allergens().find(a => a.key === key)?.label ?? key;
  }

  // ── Speichern ────────────────────────────────────────────────────────────
  save(): void {
    this.saving.set(true);
    this.error.set(null);
    this.api.save(this.sections()).subscribe({
      next: res => {
        this.saving.set(false);
        this.dirty.set(false);
        this.fromImport.set(false);
        this.closed.emit(res.sections.reduce((n, s) => n + s.gerichte.length, 0));
      },
      error: err => {
        this.saving.set(false);
        this.error.set(err?.error?.error ?? 'Speichern fehlgeschlagen.');
      },
    });
  }
}
