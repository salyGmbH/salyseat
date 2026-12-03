import { Injectable, inject } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable, catchError, of } from 'rxjs';

import { environment } from '../../environments/environment';

export interface WidgetVenueTable {
  id: number;
  type: 'round' | 'square' | 'long';
  x: number;
  y: number;
  seats: number;
  scale: number;
  rotation: number;
  mergedWith?: number;
  /** Vom Admin im Tischplan-Editor ("Kombinieren-Modus") verknüpfte Nachbartische. */
  combinableWith?: number[];
  /**
   * Vom Nutzer frei vergebbare Tischnummer/-bezeichnung (siehe PlacedTable im
   * Admin-Bereich). Wird dem Gast anstelle der internen `id` angezeigt, wenn
   * gesetzt — `id` bleibt intern als technischer Identifier unverändert.
   */
  displayNumber?: string;
}

export interface WidgetVenueWall {
  id: number;
  x: number;
  y: number;
  length: number;
  rotation: number;
}

export type WidgetDecorType =
  | 'plant' | 'pillar' | 'door' | 'window' | 'stairs' | 'wc'
  | 'entrance' | 'bar' | 'stage' | 'coatrack' | 'sofa' | 'cashier' | 'label';

export interface WidgetVenueDecor {
  id: number;
  type: WidgetDecorType;
  x: number;
  y: number;
  rotation: number;
  scale: number;
  text?: string; // nur für type === 'label'
}

export interface VenueBlockedRange {
  date_from: string;
  date_to:   string;
  full_day:  boolean;
  time_from: string | null;
  time_to:   string | null;
}

export interface WidgetVenue {
  id:            string;
  name:          string;
  category:      string;
  address:       string | null;
  tables:        WidgetVenueTable[];
  walls:         WidgetVenueWall[];
  decors:        WidgetVenueDecor[];
  blockedRanges: VenueBlockedRange[];
}

export interface WidgetPageBackground {
  type:           'color' | 'image';
  value:          string;
  gradient?:      boolean;
  gradientColor2?: string;
}

export interface WidgetDesignConfig {
  layout:           string;
  /** Hero-Foto des Karten-Stils (Design 1). */
  imageUrl:         string | null;
  /**
   * Hintergrundbild des Hotel-Stils (Design 2). Früher teilte sich der
   * Hotel-Stil `imageUrl` mit dem Karten-Stil. `undefined` heißt: dieser Tenant
   * hat seit der Trennung nicht gespeichert → auf `imageUrl` zurückfallen,
   * damit bestehende Widgets unverändert aussehen.
   */
  sidebarImage?:    string | null;
  headingTitle:     string;
  headingSubtitle:  string;
  headingAlignment: string;
  showSubtitle:     boolean;
  fontFamily:       string;
  fontSize:         string;
  colorPrimary:     string;
  colorText:        string;
  colorBackground:  string;
  cardBackground?:        string;
  cardBackgroundImage?:   string | null;
  sidebarBackgroundImage?: string | null;
  stackedBackgroundImage?: string | null;
  plannerBackgroundImage?: string | null;
  pageBackground?:        WidgetPageBackground;
  buttonLabel:      string;
  cornerRadius:     string;
}

export interface WidgetAllergen {
  key:    string;
  label:  string;
  color:  string;
  icon?:  string;
}

export type WidgetPackageCategory = 'menu' | 'event' | 'feier' | 'sonstiges';

/** Öffentliche, gebuchte Package-Auswahl — reine Info/Kalkulation, keine Zahlung im Widget. */
export interface WidgetPackage {
  id:             string;
  name:           string;
  description:    string;
  category:       WidgetPackageCategory;
  pricePerPerson: number;
  minPeople:      number;
  maxPeople:      number;
  durationHours:  number | null;
  includes:       string[];
  image?:         string | null;
  /** Gesamtkontingent; null = unbegrenzt. */
  totalQuantity:  number | null;
  /** Vom Backend live berechnet: totalQuantity abzüglich bereits gebuchter Menge (nicht stornierte Reservierungen). null = unbegrenzt. */
  remaining:      number | null;
  /** Gültigkeitszeitraum (YYYY-MM-DD) — außerhalb dessen ist das Package im Widget nicht buchbar. */
  validFrom:      string | null;
  validTo:        string | null;
}

export interface WidgetFunctionalConfig {
  intervall:               number;
  speisekarte:             boolean;
  speisekarteType:         string;
  speisekarteUrl:          string;
  speisekartePdfName:      string;
  /** Virtueller 360°-Rundgang (Backend setzt false ohne Add-on/Standpunkte). */
  virtualTour?:            boolean;
  ausstehendBestaetigung:  boolean;
  raumauswahl:             boolean;
  raumauswahlAktiveIds:    string[];
  hinweistext:             boolean;
  hinweistextUeberschrift: string;
  hinweistextInhalt:       string;
  hinweistextFooter:       string;
  pflichtfelder:           string[];
  maxPersonen:             number;
  maxPersonenText:         string;
  maxPersonenPhone:        string;
  maxPersonenEmail:        string;
  kinderStuehleAktiv:      boolean;
  kinderStuehleGesamt:     number;
  kinderStuehleOnline:     number;
  rollstuhlAktiv:          boolean;
  hundAktiv:               boolean;
  allergeneAktiv:          boolean;
  vorausbuchungEinheit:    string;
  vorausbuchungWert:       number;
  mindestvorlaufMinuten:   number;
  tischartenAktiv:         boolean;
  tischartenAktiveTypes:   string[];
  tischartenAuswahlModus:  string;
  onlineAenderungen:       boolean;
  onlineAenderungenMinuten: number;
  onlineStornierung:       boolean;
  onlineStornierungMinuten: number;
  defaultDurationMinutes?: number;
  cleanupMinutes?:         number;
  zahlungAktiv?:           boolean;
  zahlungPflicht?:         boolean;
  noShowSchutzAktiv?:      boolean;
  noShowMode?:             'always' | 'risk_based';
  noShowBetragCents?:      number;
  noShowWidgetText?:       string;
  venueReihenfolge?:       { venueId: string; onlineVerfuegbar: boolean }[];
  wartelisteAktiv?:            boolean;
  wartelisteMaxPlaetze?:       number;
  wartelisteKanal?:            'email' | 'telefon' | 'beide';
  wartelisteAntwortStunden?:   number;
  wartelisteHinweis?:          string;
  packageBuchung?:             boolean;
  /** Essenswünsche (unverbindliche Vorauswahl aus der Speisekarte) aktiv? */
  essenswuensche?:             boolean;
}

/** Speisekarte für die Essenswünsche — nur Rubriken mit Gerichten. */
export interface PreorderMenuSection {
  id:     string;
  title:  string;
  dishes: { id: string; name: string; description: string; price: string; allergene: string[] }[];
}

export type WidgetLang = 'de' | 'en';

export interface WidgetConfig {
  name:              string;
  venues:            WidgetVenue[];
  widgetDesign:      WidgetDesignConfig      | null;
  widgetFunctional:  WidgetFunctionalConfig  | null;
  widgetLanguage?:   WidgetLang;
  closedWeekdays:       number[];
  openingSchedule?:     Record<number, { open_time: string | null; close_time: string | null; breaks: { from: string; to: string }[] }>;
  specialClosedRanges?: { date_from: string; date_to: string }[];
  allergene?:           WidgetAllergen[];
  packages?:            WidgetPackage[];
  preorderMenu?:        PreorderMenuSection[];
  stripePublishableKey?: string | null;
  /** Automatische Rückgewinnungs-Mail aktiv? Steuert den Hinweis-Text beim Kontaktformular (§7 Abs. 3 UWG). */
  winbackEnabled?: boolean;
}

export interface CreateReservationPayload {
  venue_id:          string;
  guest_name:        string;
  guest_first_name?: string;
  guest_email:       string;
  guest_phone?:      string;
  party_size:        number;
  starts_at:         string;
  notes?:            string;
  occasion?:         string;
  table_id?:         number;
  duration_minutes?: number;
  packages?:         { package_id: string; quantity: number }[];
  kinder_stuehle?:   number;
  /** Unverbindliche Essenswünsche — Name/Preis bestimmt der Server aus der Speisekarte. */
  preorder_items?:   { dish_id: string; quantity: number }[];
}

export interface CreateReservationResponse {
  reservation: {
    id:         string;
    token:      string;
    venue_id:   string;
    guest_name: string;
    party_size: number;
    starts_at:  string;
    ends_at:    string;
    status:     string;
    /** Ergebnis der No-Show-Risiko-Entscheidung (nur bei Modus 'risk_based' vom statischen Schalter abweichend). */
    deposit_required?: boolean;
    [key: string]: unknown;
  };
  message: string;
}

/** Teilmenge von ReservationDto::toArray() (Backend) — nur die hier tatsächlich genutzten Felder. */
export interface ReservationLookup {
  guest_name: string;
  venue_name: string;
  starts_at:  string;
  ends_at:    string;
  party_size: number;
  [key: string]: unknown;
}

export interface JoinWaitlistPayload {
  venue_id:          string;
  requested_at:      string;
  party_size:        number;
  guest_name:        string;
  guest_first_name?: string;
  guest_email:       string;
  guest_phone?:      string;
  notes?:            string;
}

export interface JoinWaitlistResponse {
  waitlist_entry: {
    id:           string;
    status:       string;
    venue_id:     string;
    venue_name:   string;
    guest_first_name: string | null;
    guest_name:   string;
    guest_email:  string;
    guest_phone:  string | null;
    notes:        string | null;
    party_size:   number;
    requested_at: string;
    created_at:   string;
  };
  message: string;
}

export interface PaymentIntentResponse {
  client_secret: string;
  amount_cents:  number;
  currency:      string;
}

export interface Break {
  from: string;
  to: string;
}

export interface BookedPeriod {
  tableNumber: number;
  from: string;
  to: string;
}

export interface DayAvailability {
  open: boolean;
  open_time: string | null;
  close_time: string | null;
  breaks: Break[];
  reason: string | null;
  bookedTableNumbers: number[];
  blockedTableNumbers?: number[];
  bookedPeriods?: BookedPeriod[];
  totalTables?: number;
  /** Zeitfenster-Sperren für diesen Raum (nicht ganztägig) */
  blockedRanges?: { from: string; to: string }[];
  /** Summe bereits verbrauchter Kinderstühle bei zeitlich überlappenden Reservierungen. */
  bookedKinderStuehle?: number;
}

@Injectable({ providedIn: 'root' })
export class ReservationsService {
  private readonly http = inject(HttpClient);
  private readonly base = `${environment.apiUrl}/widget/reservations`;
  private readonly availBase = `${environment.apiUrl}/widget/availability`;
  private readonly waitlistBase = `${environment.apiUrl}/widget/waitlist`;

  loadConfig(publicKey: string): Observable<WidgetConfig> {
    return this.http.get<WidgetConfig>(`${this.base}/config/${publicKey}`).pipe(
      catchError(() => of({ name: 'Restaurant', venues: [], widgetDesign: null, widgetFunctional: null, closedWeekdays: [] }))
    );
  }

  checkAvailability(venueId: string, date: string, time?: string): Observable<DayAvailability> {
    const timeParam = time ? `&time=${time}` : '';
    return this.http.get<DayAvailability>(`${this.availBase}?venue_id=${venueId}&date=${date}${timeParam}`).pipe(
      catchError(() => of({ open: true, open_time: null, close_time: null, breaks: [], reason: null, bookedTableNumbers: [] }))
    );
  }

  create(payload: CreateReservationPayload): Observable<CreateReservationResponse> {
    return this.http.post<CreateReservationResponse>(this.base, payload);
  }

  joinWaitlist(payload: JoinWaitlistPayload): Observable<JoinWaitlistResponse> {
    return this.http.post<JoinWaitlistResponse>(this.waitlistBase, payload);
  }

  /** Für die Storno-Seite (/stornieren?token=…) — nur die dort angezeigten Felder typisiert. */
  getStatusByToken(token: string): Observable<{ status: string; venue_name: string; guest_name: string; starts_at: string; party_size: number }> {
    return this.http.get<{ status: string; venue_name: string; guest_name: string; starts_at: string; party_size: number }>(`${this.base}/${token}`);
  }

  cancelByToken(token: string): Observable<{ message: string }> {
    return this.http.delete<{ message: string }>(`${this.base}/${token}`);
  }

  createPaymentIntent(reservationToken: string, mode: 'charge' | 'authorize' = 'charge'): Observable<PaymentIntentResponse> {
    return this.http.post<PaymentIntentResponse>(
      `${environment.apiUrl}/widget/payment-intent`,
      { reservation_token: reservationToken, mode },
    );
  }

  /**
   * Reservierung anhand der Stripe payment_intent-ID nachladen — für die
   * Rückkehr von einer 3-D-Secure-/SEPA-Zahlungsbestätigung, bei der Stripe
   * per vollständigem Seiten-Reload auf die Widget-URL zurückleitet (siehe
   * confirmPayment() in start.component.ts). Der Angular-State (Gastname,
   * Reservation-Token …) geht dabei verloren; nur der von Stripe selbst an
   * die Redirect-URL angehängte payment_intent-Parameter bleibt übrig.
   */
  getByPaymentIntent(paymentIntentId: string): Observable<ReservationLookup> {
    return this.http.get<ReservationLookup>(`${this.base}/by-payment-intent/${paymentIntentId}`);
  }
}

// ─── Helfer: Datum + Uhrzeit → ATOM-String (mit lokalem TZ-Offset) ────────
export function toAtomDateTime(date: string, time: string): string {
  const local = new Date(`${date}T${time}:00`);
  const offsetMinutes = -local.getTimezoneOffset();
  const sign = offsetMinutes >= 0 ? '+' : '-';
  const abs = Math.abs(offsetMinutes);
  const hh = String(Math.floor(abs / 60)).padStart(2, '0');
  const mm = String(abs % 60).padStart(2, '0');
  return `${date}T${time}:00${sign}${hh}:${mm}`;
}
