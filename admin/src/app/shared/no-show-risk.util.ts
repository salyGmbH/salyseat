/**
 * Spiegelt NoShowRiskScorer.php (backend/src/Module/Reservation/Domain/Service/)
 * für die Beispielrechnung in den Kreditkarte-Einstellungen — reine
 * Anschauungs-Logik, die tatsächliche Entscheidung trifft immer das Backend
 * bei der Buchung selbst. Gewichte hier ändern? Dann auch im Backend anpassen,
 * sonst zeigt die Vorschau etwas anderes als real passiert.
 */

const NEW_GUEST_POINTS    = 15;
const UNRELIABLE_SCALE    = 0.6;
const LAST_MINUTE_HOURS   = 3;
const LAST_MINUTE_POINTS  = 20;
const FAR_FUTURE_DAYS     = 30;
const FAR_FUTURE_POINTS   = 10;
const LARGE_GROUP_SIZE    = 8;
const LARGE_GROUP_POINTS  = 15;
const MEDIUM_GROUP_SIZE   = 6;
const MEDIUM_GROUP_POINTS = 8;

export interface NoShowRiskExample {
  labelKey: string;
  /** null = neuer Gast ohne Historie */
  reliabilityPercent: number | null;
  leadTimeHours: number;
  partySize: number;
}

export function calculateNoShowRiskScore(ex: NoShowRiskExample): number {
  let points = 0;

  if (ex.reliabilityPercent === null) {
    points += NEW_GUEST_POINTS;
  } else if (ex.reliabilityPercent < 100) {
    points += Math.round((100 - ex.reliabilityPercent) * UNRELIABLE_SCALE);
  }

  if (ex.leadTimeHours < LAST_MINUTE_HOURS) {
    points += LAST_MINUTE_POINTS;
  } else if (ex.leadTimeHours > FAR_FUTURE_DAYS * 24) {
    points += FAR_FUTURE_POINTS;
  }

  if (ex.partySize >= LARGE_GROUP_SIZE) {
    points += LARGE_GROUP_POINTS;
  } else if (ex.partySize >= MEDIUM_GROUP_SIZE) {
    points += MEDIUM_GROUP_POINTS;
  }

  return Math.min(100, points);
}

export const NO_SHOW_RISK_EXAMPLES: NoShowRiskExample[] = [
  { labelKey: 'stripe_settings.noshow_example_regular',   reliabilityPercent: 100, leadTimeHours: 72,  partySize: 2 },
  { labelKey: 'stripe_settings.noshow_example_new',       reliabilityPercent: null, leadTimeHours: 72,  partySize: 2 },
  { labelKey: 'stripe_settings.noshow_example_unreliable', reliabilityPercent: 49,  leadTimeHours: 72,  partySize: 2 },
  { labelKey: 'stripe_settings.noshow_example_risky',     reliabilityPercent: null, leadTimeHours: 1,   partySize: 9 },
];