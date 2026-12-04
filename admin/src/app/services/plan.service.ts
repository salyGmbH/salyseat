import { Injectable, computed, inject, signal } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable, catchError, map, of, shareReplay, tap } from 'rxjs';
import { AuthService } from './auth.service';
import { Plan } from './auth.types';

export type PlanFeature =
  | 'notizen'
  | 'speisekarte'
  | 'email-design'
  | 'schichtplan'
  | 'widget-tischauswahl'
  | 'telefonassistent'
  | 'statistiken'
  | 'bewertungen';

const PLAN_RANK: Record<Plan, number> = {
  tisch:  1,
  menu:   2,
  maitre: 3,
};

const FEATURE_MIN_PLAN: Record<PlanFeature, Plan> = {
  'notizen':            'menu',
  'speisekarte':        'menu',
  'email-design':       'maitre',
  'schichtplan':        'maitre',
  'widget-tischauswahl':'maitre',
  'telefonassistent':   'maitre',
  'statistiken':        'menu',
  'bewertungen':        'menu',
};

/** Vom Superadmin gepflegter Add-on-Katalog — siehe /api/v1/admin/addons. */
export interface AddonDefinition {
  key:               string;
  name:              string;
  description:       string | null;
  priceCents:        number | null;
  minPlan:           Plan | null;
  includedFromPlan:  Plan | null;
  icon:              string;
  status:            'active' | 'soon';
}

@Injectable({ providedIn: 'root' })
export class PlanService {
  private readonly auth = inject(AuthService);
  private readonly http = inject(HttpClient);

  readonly currentPlan = computed<Plan>(() => this.auth.user()?.plan ?? 'tisch');

  /** Preise in Cent pro Plan, geladen von /api/v1/admin/pricing. */
  readonly prices = signal<Record<Plan, number> | null>(null);

  /** Add-on-Katalog, geladen von /api/v1/admin/addons — Quelle für hasAddon()/canPurchaseAddon(). */
  readonly addons = signal<AddonDefinition[]>([]);

  loadPrices(): void {
    this.http.get<Record<Plan, number>>('/api/v1/admin/pricing').subscribe({
      next: p => this.prices.set(p),
      error: () => { /* Preise bleiben null — Anzeige blendet sie dann aus */ },
    });
  }

  loadAddons(): void {
    this.http.get<AddonDefinition[]>('/api/v1/admin/addons').subscribe({
      next: a => { this.addons.set(a); this.addonsLoaded = true; },
      error: () => { /* Katalog bleibt leer — Add-on-Grid zeigt dann nichts an */ },
    });
  }

  /**
   * Katalog einmal laden, falls noch nicht geschehen — für den addonGuard.
   *
   * Ob ein Add-on "ab Plan X enthalten" ist, steht nur im Katalog. Den lud
   * bisher erst die Sidebar (ngOnInit) — also NACH dem Guard der ersten
   * Navigation. Beim direkten Aufruf/Neuladen von z. B. /einstellungen/speisekarte
   * war der Katalog dadurch noch leer, hasAddon() lieferte false und man
   * landete fälschlich auf /einstellungen/abo.
   * Schlägt das Laden fehl, gilt der bisherige Stand (leerer Katalog).
   */
  ensureAddons(): Observable<void> {
    if (this.addonsLoaded) return of(undefined);
    this.addonsRequest ??= this.http.get<AddonDefinition[]>('/api/v1/admin/addons').pipe(
      tap(a => { this.addons.set(a); this.addonsLoaded = true; }),
      map(() => undefined),
      catchError(() => { this.addonsRequest = null; return of(undefined); }),
      shareReplay(1),
    );
    return this.addonsRequest;
  }

  private addonsLoaded = false;
  private addonsRequest: Observable<void> | null = null;

  can(feature: PlanFeature): boolean {
    const rank = PLAN_RANK[this.currentPlan()];
    const required = PLAN_RANK[FEATURE_MIN_PLAN[feature]];
    return rank >= required;
  }

  readonly planLabel = computed(() => {
    const labels: Record<Plan, string> = { tisch: 'Tisch', menu: 'Menü', maitre: 'Maître' };
    return labels[this.currentPlan()];
  });

  minPlanLabel(feature: PlanFeature): string {
    const labels: Record<Plan, string> = { tisch: 'Tisch', menu: 'Menü', maitre: 'Maître' };
    return labels[FEATURE_MIN_PLAN[feature]];
  }

  hasAddon(key: string): boolean {
    if (this.auth.user()?.addons?.includes(key)) return true;
    // Manche Add-ons sind ab einem bestimmten Plan automatisch enthalten
    const def = this.addons().find(a => a.key === key);
    if (def?.includedFromPlan) {
      return PLAN_RANK[this.currentPlan()] >= PLAN_RANK[def.includedFromPlan];
    }
    return false;
  }

  /** Ob das aktuelle Abo hoch genug ist, um dieses Add-on überhaupt buchen zu können. */
  canPurchaseAddon(key: string): boolean {
    const min = this.addons().find(a => a.key === key)?.minPlan;
    if (!min) return true;
    return PLAN_RANK[this.currentPlan()] >= PLAN_RANK[min];
  }

  addonMinPlanLabel(key: string): string {
    const min = this.addons().find(a => a.key === key)?.minPlan;
    if (!min) return '';
    const labels: Record<Plan, string> = { tisch: 'Tisch', menu: 'Menü', maitre: 'Maître' };
    return labels[min];
  }

  /**
   * Plan-Label falls dieses Add-on ab einem bestimmten Plan automatisch enthalten ist
   * (statt separat gebucht werden zu müssen) — leer wenn es ein reines Add-on ohne
   * Plan-Bezug ist.
   */
  addonIncludedFromLabel(key: string): string {
    const from = this.addons().find(a => a.key === key)?.includedFromPlan;
    if (!from) return '';
    const labels: Record<Plan, string> = { tisch: 'Tisch', menu: 'Menü', maitre: 'Maître' };
    return labels[from];
  }

  // ── Kostenübersicht (tatsächlich zu zahlender Betrag) ───────────────────────

  /** Vertragsdauer laut Superadmin-Pflege — steuert den Monats-Aufschlag. null = noch nicht festgelegt. */
  readonly contractDuration = computed(() => this.auth.user()?.contractDuration ?? null);

  /** Nächste rechnerische Fälligkeit (ISO-Datum) — null solange kein Vertragsbeginn hinterlegt ist. */
  readonly nextDueDate = computed(() => this.auth.user()?.nextDueDate ?? null);

  readonly MONTHLY_SURCHARGE = 1.10;

  /**
   * Nur die tatsächlich SEPARAT GEBUCHTEN Add-ons (nicht die, die durch den
   * Plan automatisch enthalten sind — die sind schon im Plan-Preis drin und
   * dürften sonst doppelt berechnet werden).
   */
  readonly purchasedAddons = computed<AddonDefinition[]>(() => {
    const purchasedKeys = this.auth.user()?.addons ?? [];
    return this.addons().filter(a => purchasedKeys.includes(a.key) && a.priceCents != null);
  });

  /**
   * Gesamtkosten pro Monat in Cent: Plan-Preis + separat gebuchte Add-ons,
   * inkl. 10%-Monats-Aufschlag falls contractDuration === 'monthly' (spiegelt
   * denselben Aufschlag, der auch im Superadmin und in der Plan-Vorschau
   * dieser Seite angezeigt wird). null solange kein Plan-Preis geladen ist.
   */
  readonly totalMonthlyCents = computed<number | null>(() => {
    const planCents = this.prices()?.[this.currentPlan()];
    if (planCents == null) return null;

    const addonSum = this.purchasedAddons().reduce((sum, a) => sum + (a.priceCents ?? 0), 0);
    const base = planCents + addonSum;

    return this.contractDuration() === 'monthly' ? Math.round(base * this.MONTHLY_SURCHARGE) : base;
  });
}
