export type FloorReservationStatus =
  | 'upcoming'
  | 'confirmed'
  | 'late'
  | 'seated'
  | 'expired'
  | 'cleanup'
  | 'completed'
  | 'cancelled'
  | 'no-show';

export interface FloorReservation {
  id: string;
  backendId?: string;
  roomId: string;
  guestName: string;
  guestFirstName?: string;
  occasion?: string;
  partySize: number;
  date: string;
  time: string;
  durationMinutes: number;
  tableId?: number;
  /** Mehrere zusammengeführte Tische für eine Reservierung. */
  tableIds?: number[];
  status: FloorReservationStatus;
  notes?: string;
  phone?: string;
  gasttypen?: string[];
  hinweise?: string[];
  guestId?: string;
  guestEmail?: string;
  guestInternalNotes?: string;
  guestBlocked?: boolean;
  guestBlockedReason?: string;
  guestNoShowCount?: number;
  paymentStatus?:        string | null;
  paymentCaptureMethod?: string | null;
  source?:               string | null;
  hotelRoomNumber?:      string | null;
  packages?:             FloorReservationPackage[];
  /** Anzahl gebuchter Kinderstühle (0/undefined = keine). */
  kinderStuehle?:        number;
  createdAt: number;
  updatedAt: number;
  /**
   * Zeitpunkt des tatsächlichen Check-outs (Wechsel auf Status "cleanup").
   * Getrennt von updatedAt, da updatedAt bei jedem Patch/Reload überschrieben
   * wird und damit die Cleanup-Pufferzeit sonst bei jedem Backend-Sync
   * verlängert würde.
   */
  checkedOutAt?: number;
}

export interface FloorReservationPackage {
  packageId:       string;
  packageName:     string;
  pricePerPerson:  number | null;
  quantity:        number;
}

export const STATUS_LABELS: Record<FloorReservationStatus, string> = {
  upcoming:  'Warteliste',
  confirmed: 'Geplant',
  late:      'Verspätet',
  seated:    'Eingecheckt',
  expired:   'Überfällig',
  cleanup:   'Wird gereinigt',
  completed: 'Beendet',
  cancelled: 'Storniert',
  'no-show': 'Nicht erschienen',
};
