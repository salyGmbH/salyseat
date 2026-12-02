export type ReservationStatus = 'pending' | 'confirmed' | 'seated' | 'cleanup' | 'completed' | 'cancelled' | 'no_show';

export interface Reservation {
  id: string;
  token: string;
  status: ReservationStatus;
  venue_id: string;
  venue_name: string;
  guest_name: string;
  guest_first_name: string | null;
  guest_email: string;
  guest_phone: string | null;
  guest_notes: string | null;
  occasion: string | null;
  party_size: number;
  table_number: number | null;
  starts_at: string;
  ends_at: string;
  admin_notes: string | null;
  created_at: string;
  /** ISO-Zeitpunkt des Wechsels in "cleanup" (null = nie/zurückgesetzt). */
  checked_out_at?: string | null;
  guest_gasttypen: string[];
  guest_hinweise: string[];
  guest_id: string | null;
  guest_internal_notes: string | null;
  guest_blocked: boolean;
  guest_blocked_reason: string | null;
  guest_no_show_count: number;
  // Herkunft der Reservierung — wird vom Backend später befüllt
  source?: 'online' | 'admin' | 'walk_in';
  // Gebuchte Packages mit Menge (falls im Widget ausgewählt) — Name/Preis als Snapshot zum Buchungszeitpunkt
  packages?: ReservationPackage[];
  // Anzahl gebuchter Kinderstühle
  kinder_stuehle?: number;
  // Unverbindliche Essenswünsche aus dem Widget (Snapshot zum Buchungszeitpunkt)
  preorder_items?: { dish_id: string; dish_name: string; section_title: string | null; price: string | null; quantity: number }[];
}

export interface ReservationPackage {
  package_id: string;
  package_name: string;
  price_per_person: number | null;
  quantity: number;
}

export interface ReservationListResponse {
  reservations: Reservation[];
  total: number;
  limit: number;
  offset: number;
}

export const STATUS_LABELS: Record<ReservationStatus, string> = {
  pending:   'Ausstehend',
  confirmed: 'Bestätigt',
  seated:    'Eingecheckt',
  cleanup:   'Wird gereinigt',
  completed: 'Abgeschlossen',
  cancelled: 'Storniert',
  no_show:   'No-Show',
};
