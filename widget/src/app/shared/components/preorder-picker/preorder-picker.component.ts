import { ChangeDetectionStrategy, Component, EventEmitter, Input, Output, computed, signal } from '@angular/core';
import { PreorderMenuSection, WidgetAllergen } from '../../../services/reservations.service';
import { WidgetLabels } from '../../../services/widget-i18n.service';

/** Muss zu PreorderSelection (Backend) passen: max. 20 pro Gericht, max. 4 pro Person. */
export const PREORDER_MAX_PER_DISH   = 20;
export const PREORDER_MAX_PER_PERSON = 4;

/**
 * Essenswünsche im Buchungs-Widget: Gerichte aus der digitalen Speisekarte mit
 * Menge vormerken — unverbindlich, keine Bestellung/Zahlung. Standardmäßig
 * zugeklappt, damit Gäste ohne Interesse keinen Extra-Schritt spüren.
 *
 * Zustand (Mengen) hält die Startseite; diese Komponente zeigt nur an und meldet
 * Änderungen — so überlebt die Auswahl einen Layout-/Schrittwechsel.
 */
@Component({
  selector: 'wdg-preorder-picker',
  standalone: true,
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './preorder-picker.component.html',
  styleUrl: './preorder-picker.component.scss',
})
export class PreorderPickerComponent {
  private readonly _menu       = signal<PreorderMenuSection[]>([]);
  private readonly _quantities = signal<Record<string, number>>({});
  private readonly _people     = signal(1);
  private readonly _allergens  = signal<WidgetAllergen[]>([]);

  @Input({ required: true }) set menu(v: PreorderMenuSection[]) { this._menu.set(v ?? []); }
  @Input({ required: true }) set quantities(v: Record<string, number>) { this._quantities.set(v ?? {}); }
  @Input({ required: true }) set people(v: number) { this._people.set(Math.max(1, v || 1)); }
  @Input() set allergens(v: WidgetAllergen[]) { this._allergens.set(v ?? []); }
  @Input({ required: true }) labels!: WidgetLabels;

  @Output() quantitiesChange = new EventEmitter<Record<string, number>>();

  readonly open = signal(false);
  readonly sections = this._menu.asReadonly();

  readonly total = computed(() => Object.values(this._quantities()).reduce((a, n) => a + n, 0));
  readonly maxTotal = computed(() => PREORDER_MAX_PER_PERSON * this._people());
  readonly atTotalLimit = computed(() => this.total() >= this.maxTotal());

  qty(id: string): number {
    return this._quantities()[id] ?? 0;
  }

  canIncrement(id: string): boolean {
    return !this.atTotalLimit() && this.qty(id) < PREORDER_MAX_PER_DISH;
  }

  increment(id: string): void {
    if (!this.canIncrement(id)) return;
    this.emit({ ...this._quantities(), [id]: this.qty(id) + 1 });
  }

  decrement(id: string): void {
    const cur = this.qty(id);
    if (cur <= 0) return;
    const next = { ...this._quantities(), [id]: cur - 1 };
    if (next[id] === 0) delete next[id];
    this.emit(next);
  }

  /** "18,90" → "18,90 €"; Freitext mit eigener Währung bleibt unverändert. */
  price(p: string): string {
    const v = (p ?? '').trim();
    if (!v) return '';
    return /[€$£]|eur/i.test(v) ? v : `${v} €`;
  }

  allergenLabel(key: string): string {
    return this._allergens().find(a => a.key === key)?.label ?? key;
  }

  private emit(next: Record<string, number>): void {
    this._quantities.set(next);
    this.quantitiesChange.emit(next);
  }
}
