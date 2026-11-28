/**
 * Gast-seitiger "Zum Kalender hinzufügen"-Export für eine einzelne
 * Reservierung (Erfolgs-Bildschirm im Widget) — bewusst getrennt vom
 * server-seitigen Kalender-Abo-Feed (IcsFeedGenerator.php), der ALLE
 * Reservierungen eines Tenants für das Personal bereitstellt. Hier geht es
 * um genau EIN Event für den Gast selbst, rein clientseitig aus der
 * Create-Reservation-Response gebaut — kein Backend-Roundtrip nötig, da die
 * Response bereits startsAt/endsAt mit der korrekten (server-seitig via
 * Venue-Timezone berechneten) Offset-Angabe enthält (siehe
 * ReservationController::parseStartsAtInVenueTimezone im Backend).
 *
 * Escaping/Zeilenfaltung sind bewusst identisch zu IcsFeedGenerator.php
 * gehalten (RFC 5545 §3.1/§3.3.11), auch wenn der Code nicht geteilt werden
 * kann (PHP-Backend vs. TS-Frontend).
 */

export interface CalendarEventInput {
  title:       string;
  description: string;
  location:    string;
  /** ATOM/ISO-8601 mit Offset — z. B. aus CreateReservationResponse.reservation.starts_at. */
  startsAt:    string;
  endsAt:      string;
}

function toUtcStamp(iso: string): string {
  return new Date(iso).toISOString().replace(/[-:]/g, '').split('.')[0] + 'Z';
}

export function buildGoogleCalendarUrl(e: CalendarEventInput): string {
  const params = new URLSearchParams({
    action:  'TEMPLATE',
    text:    e.title,
    dates:   `${toUtcStamp(e.startsAt)}/${toUtcStamp(e.endsAt)}`,
    details: e.description,
    location: e.location,
  });
  return `https://calendar.google.com/calendar/render?${params.toString()}`;
}

export function buildOutlookCalendarUrl(e: CalendarEventInput): string {
  const params = new URLSearchParams({
    path:    '/calendar/action/compose',
    rru:     'addevent',
    startdt: new Date(e.startsAt).toISOString(),
    enddt:   new Date(e.endsAt).toISOString(),
    subject: e.title,
    body:    e.description,
    location: e.location,
  });
  return `https://outlook.live.com/calendar/0/deeplink/compose?${params.toString()}`;
}

/** RFC 5545 §3.3.11 TEXT-Escaping — identisch zu IcsFeedGenerator::escape(). */
function escapeIcs(value: string): string {
  return value
    .replace(/\\/g, '\\\\')
    .replace(/;/g, '\\;')
    .replace(/,/g, '\\,')
    .replace(/\r\n|\n/g, '\\n');
}

/**
 * Faltet Zeilen > 75 Byte nach RFC 5545 §3.1 (CRLF + führendes Leerzeichen
 * als Fortsetzung), multibyte-sicher — identisch zu IcsFeedGenerator::foldLine().
 */
function foldLine(line: string): string {
  const bytes = new TextEncoder().encode(line);
  if (bytes.length <= 75) return line;

  const chunks: string[] = [];
  let pos   = 0;
  let limit = 75;

  while (pos < bytes.length) {
    let take = Math.min(limit, bytes.length - pos);
    // Nicht mitten in einem UTF-8-Multibyte-Zeichen schneiden.
    while (take > 0 && pos + take < bytes.length && (bytes[pos + take] & 0xc0) === 0x80) take--;
    chunks.push(new TextDecoder().decode(bytes.slice(pos, pos + take)));
    pos   += take;
    limit  = 74; // Fortsetzungszeilen: 1 Byte für das führende Leerzeichen abziehen
  }

  return chunks.join('\r\n ');
}

export function buildIcsContent(e: CalendarEventInput, uid: string): string {
  const now = new Date().toISOString().replace(/[-:]/g, '').split('.')[0] + 'Z';
  const lines = [
    'BEGIN:VCALENDAR',
    'VERSION:2.0',
    'PRODID:-//Salyseat//Reservierungen//DE',
    'CALSCALE:GREGORIAN',
    'METHOD:PUBLISH',
    'BEGIN:VEVENT',
    `UID:${uid}@salyseat`,
    `DTSTAMP:${now}`,
    `DTSTART:${toUtcStamp(e.startsAt)}`,
    `DTEND:${toUtcStamp(e.endsAt)}`,
    `SUMMARY:${escapeIcs(e.title)}`,
    `DESCRIPTION:${escapeIcs(e.description)}`,
    `LOCATION:${escapeIcs(e.location)}`,
    'STATUS:CONFIRMED',
    'END:VEVENT',
    'END:VCALENDAR',
  ];
  return lines.map(foldLine).join('\r\n') + '\r\n';
}

/** Löst einen Browser-Download der .ics-Datei aus (Apple Kalender & Co.). */
export function downloadIcs(filename: string, content: string): void {
  const blob = new Blob([content], { type: 'text/calendar;charset=utf-8' });
  const url  = URL.createObjectURL(blob);
  const a    = document.createElement('a');
  a.href     = url;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  document.body.removeChild(a);
  URL.revokeObjectURL(url);
}