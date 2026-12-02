import { Injectable, inject } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable } from 'rxjs';

/** Essenswunsch einer Reservierung (Snapshot zum Buchungszeitpunkt). */
export interface PreorderItem {
  dish_id: string;
  dish_name: string;
  section_title: string | null;
  price?: string | null;
  quantity: number;
}

export interface PreorderDay {
  date: string;
  /** Summe pro Gericht, in Reihenfolge der Speisekarte. */
  totals: (PreorderItem & { reservations: number })[];
  reservations: {
    reservation_id: string;
    starts_at: string;
    guest_name: string;
    guest_first_name: string | null;
    party_size: number;
    table_ids: number[];
    status: string;
    items: PreorderItem[];
  }[];
}

/** Küchen-Übersicht der Essenswünsche (unverbindliche Vorauswahl aus dem Widget). */
@Injectable({ providedIn: 'root' })
export class PreorderService {
  private readonly http = inject(HttpClient);

  forDay(venueId: string, date: string): Observable<PreorderDay> {
    const params = new HttpParams().set('venue_id', venueId).set('date', date);
    return this.http.get<PreorderDay>('/api/v1/admin/preorders', { params });
  }
}
