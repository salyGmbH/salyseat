import { Component, EventEmitter, HostListener, Input, OnChanges, Output, computed, inject, signal } from '@angular/core';
import { DatePipe } from '@angular/common';
import { MatIconModule } from '@angular/material/icon';
import { PreorderDay, PreorderService } from '../../services/preorder.service';

/**
 * Küchen-Übersicht "Essenswünsche" für einen Raum und Tag: oben die Summen pro
 * Gericht (nach Rubrik der Speisekarte), darunter die Wünsche je Reservierung.
 * Stornierte / No-Show-Reservierungen zählt das Backend nicht mit.
 * Unverbindlich — dient nur der Planung (Einkauf, Mise en place).
 */
@Component({
  selector: 'app-preorder-modal',
  standalone: true,
  imports: [DatePipe, MatIconModule],
  templateUrl: './preorder-modal.component.html',
  styleUrl: './preorder-modal.component.scss',
})
export class PreorderModalComponent implements OnChanges {
  private readonly preorders = inject(PreorderService);

  @Input() open = false;
  @Input({ required: true }) venueId!: string;
  @Input() venueName = '';
  /** YYYY-MM-DD */
  @Input({ required: true }) date!: string;
  @Input() tableLabel: (id: number) => string = id => String(id);

  @Output() closed = new EventEmitter<void>();

  readonly data    = signal<PreorderDay | null>(null);
  readonly loading = signal(false);
  readonly error   = signal<string | null>(null);
  readonly tab     = signal<'kitchen' | 'reservations'>('kitchen');

  /** Summen nach Rubrik gruppiert — Reihenfolge kommt schon passend vom Backend. */
  readonly groups = computed(() => {
    const groups: { title: string; items: PreorderDay['totals'] }[] = [];
    for (const t of this.data()?.totals ?? []) {
      const title = t.section_title ?? 'Sonstiges';
      const last = groups[groups.length - 1];
      if (last && last.title === title) last.items.push(t);
      else groups.push({ title, items: [t] });
    }
    return groups;
  });

  readonly totalDishes = computed(() => (this.data()?.totals ?? []).reduce((a, t) => a + t.quantity, 0));

  ngOnChanges(): void {
    if (this.open && this.venueId && this.date) this.load();
  }

  @HostListener('document:keydown.escape')
  onEsc(): void {
    if (this.open) this.closed.emit();
  }

  private load(): void {
    this.loading.set(true);
    this.error.set(null);
    this.preorders.forDay(this.venueId, this.date).subscribe({
      next: d => { this.data.set(d); this.loading.set(false); },
      error: () => {
        this.data.set(null);
        this.error.set('Essenswünsche konnten nicht geladen werden.');
        this.loading.set(false);
      },
    });
  }

  dateLabel(): string {
    const [y, m, d] = this.date.split('-');
    return `${d}.${m}.${y}`;
  }

  guestLabel(r: PreorderDay['reservations'][number]): string {
    return r.guest_first_name ? `${r.guest_first_name} ${r.guest_name}` : r.guest_name;
  }

  tablesLabel(ids: number[]): string {
    if (!ids.length) return 'ohne Tisch';
    return (ids.length > 1 ? 'Tische ' : 'Tisch ') + ids.map(id => '#' + this.tableLabel(id)).join(' + ');
  }

  /** Druck-/Kopiervorlage für die Küche: "14× Wiener Schnitzel" je Zeile. */
  copyForKitchen(): void {
    const lines = [`Essenswünsche ${this.venueName} – ${this.dateLabel()} (unverbindlich)`, ''];
    for (const g of this.groups()) {
      lines.push(g.title.toUpperCase());
      for (const t of g.items) lines.push(`  ${t.quantity}× ${t.dish_name}`);
      lines.push('');
    }
    navigator.clipboard?.writeText(lines.join('\n').trim());
    this.copied.set(true);
    setTimeout(() => this.copied.set(false), 1500);
  }
  readonly copied = signal(false);
}
