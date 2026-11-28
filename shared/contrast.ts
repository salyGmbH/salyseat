/**
 * Gemeinsame Farb- und Kontrast-Mathematik für den Widget-Designer (admin)
 * und das ausgelieferte Widget (widget).
 *
 * WARUM ES DIESE DATEI GIBT
 * ─────────────────────────
 * Beide Apps haben dieselbe Rechnung früher jeweils selbst implementiert.
 * In `admin/.../widget.component.ts` stand sogar wörtlich im Kommentar
 * "Muss identisch zur Berechnung in WidgetDesignApplyService bleiben" —
 * eine per Hand gepflegte Kopie. Genau das ist auseinandergelaufen:
 * `previewOnPrimary` wurde in beiden Apps nachgezogen, die Absicherung der
 * Textfarbe (`ensureReadableText`) aber nur im Widget. Folge: Der Kunde
 * wählte im Designer Schwarz, die Vorschau zeigte Schwarz — das echte
 * Widget ersetzte es wegen zu geringem Kontrast still durch Weiß.
 *
 * Deshalb liegt die Logik jetzt EINMAL hier und wird von beiden Apps über
 * den tsconfig-Alias `@shared/*` importiert. Eine Abweichung zwischen
 * Vorschau und Live-Widget ist damit strukturell nicht mehr möglich.
 *
 * Bewusst frei von Angular-Imports und DOM-Zugriffen: reine Funktionen,
 * damit die Datei in beiden Apps (und in Tests) ohne Setup nutzbar ist.
 */

/**
 * Mindest-Kontrastverhältnis, ab dem eine frei gewählte Textfarbe
 * übernommen wird. WCAG AA verlangt 4,5:1 für Fließtext und 3:1 für große
 * Schrift; 3 ist hier die bewusst tolerante Untergrenze, damit Marken-
 * farben nicht unnötig verworfen werden, der Text aber sichtbar bleibt.
 */
export const CONTRAST_MIN_RATIO = 3;

/**
 * Zielwert für VORSCHLÄGE (nicht für die Prüfung). WCAG AA für Fließtext.
 *
 * Bewusst höher als CONTRAST_MIN_RATIO: Die Prüfung muss tolerant sein,
 * damit bestehende Kunden-Designs nicht plötzlich überschrieben werden.
 * Ein Vorschlag, den wir dem Kunden aktiv anbieten, sollte aber nicht
 * knapp über der Schmerzgrenze landen — mit 3,0 als Ziel kam bei einer
 * dunklen Kachel ein trübes Mittelgrau heraus, auf dem schwarze Schrift
 * zwar "erlaubt", aber unangenehm zu lesen war.
 */
export const CONTRAST_TARGET_RATIO = 4.5;

/** Dunkler Ersatzton, wenn die Wunschfarbe zu wenig Kontrast hat. */
export const FALLBACK_TEXT_DARK = '#111827';

/** Heller Ersatzton, wenn die Wunschfarbe zu wenig Kontrast hat. */
export const FALLBACK_TEXT_LIGHT = '#ffffff';

const HEX6 = /^#[0-9a-fA-F]{6}$/;

/** Prüft auf das Format #rrggbb (die einzige Form, die hier gerechnet wird). */
export function isHexColor(value: string | null | undefined): value is string {
  return typeof value === 'string' && HEX6.test(value);
}

/**
 * WCAG relative Luminanz (0 = Schwarz, 1 = Weiß).
 * Ungültige Eingaben liefern 1 — so verhält sich eine kaputte Farbe wie
 * Weiß und der Kontrast-Check schlägt eher an, statt stumm falsch zu rechnen.
 */
export function relativeLuminance(hex: string): number {
  const h = hex.replace('#', '');
  if (h.length !== 6) return 1;
  const chan = (v: number): number => {
    const c = v / 255;
    return c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4);
  };
  const r = chan(parseInt(h.slice(0, 2), 16));
  const g = chan(parseInt(h.slice(2, 4), 16));
  const b = chan(parseInt(h.slice(4, 6), 16));
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

/** WCAG-Kontrastverhältnis zweier Hex-Farben (1 = kein Kontrast, 21 = max). */
export function contrastRatio(hexA: string, hexB: string): number {
  const lA = relativeLuminance(hexA);
  const lB = relativeLuminance(hexB);
  const lighter = Math.max(lA, lB);
  const darker = Math.min(lA, lB);
  return (lighter + 0.05) / (darker + 0.05);
}

/**
 * Liefert `fgHex`, sofern es ausreichend Kontrast zu `bgHex` hat – sonst
 * Schwarz bzw. Weiß, je nachdem was auf diesem Untergrund besser lesbar ist.
 * Verhindert, dass Text oder Grafik-Elemente unsichtbar werden, wenn im
 * Widget-Designer Text- und Hintergrundfarbe zu ähnlich gewählt werden.
 */
export function ensureReadableText(
  bgHex: string,
  fgHex: string,
  minRatio: number = CONTRAST_MIN_RATIO,
): string {
  if (!isHexColor(bgHex) || !isHexColor(fgHex)) return fgHex;
  if (contrastRatio(bgHex, fgHex) >= minRatio) return fgHex;
  return readableTextOn(bgHex);
}

/** Schwarz oder Weiß – je nachdem, was auf `bgHex` besser lesbar ist. */
export function readableTextOn(bgHex: string): string {
  return contrastRatio(bgHex, FALLBACK_TEXT_DARK) >= contrastRatio(bgHex, FALLBACK_TEXT_LIGHT)
    ? FALLBACK_TEXT_DARK
    : FALLBACK_TEXT_LIGHT;
}

/**
 * Beschreibt, ob und warum eine Wunsch-Textfarbe überschrieben wird.
 * Grundlage für den Hinweis im Designer: Der Kunde soll den konkreten
 * Kontrastwert und die tatsächlich verwendete Farbe sehen, statt sich zu
 * fragen, warum das Speichern "nicht funktioniert".
 */
export interface TextContrastCheck {
  /** true, wenn die Wunschfarbe live durch `applied` ersetzt wird. */
  overridden: boolean;
  /** Kontrastverhältnis Wunschfarbe ↔ Hintergrund, auf 1 Nachkommastelle. */
  ratio: number;
  /** Die Farbe, die im Live-Widget tatsächlich gerendert wird. */
  applied: string;
  /** Der geprüfte Hintergrund (Widget-Kachel). */
  background: string;
  /** Die vom Kunden gewählte Farbe. */
  requested: string;
}

/**
 * Einmalige Auswertung für UI-Hinweise. Nutzt exakt dieselbe Schwelle und
 * dieselbe Ersatzfarben-Wahl wie `ensureReadableText`, damit der angezeigte
 * Hinweis nie etwas anderes behauptet als das, was gerendert wird.
 */
export function checkTextContrast(
  bgHex: string,
  fgHex: string,
  minRatio: number = CONTRAST_MIN_RATIO,
): TextContrastCheck {
  const applied = ensureReadableText(bgHex, fgHex, minRatio);
  const valid = isHexColor(bgHex) && isHexColor(fgHex);
  return {
    overridden: applied.toLowerCase() !== fgHex.toLowerCase(),
    ratio: valid ? Math.round(contrastRatio(bgHex, fgHex) * 10) / 10 : 0,
    applied,
    background: bgHex,
    requested: fgHex,
  };
}

/**
 * Wahrgenommene Helligkeit nach Rec. 601. Bewusst NICHT die WCAG-Luminanz:
 * Für die Entscheidung "helle oder dunkle Oberfläche" (und damit für die
 * abgeleiteten muted/border/soft-Töne) liefert Rec. 601 das Ergebnis, das
 * dem visuellen Eindruck näher kommt.
 */
export function isDarkBackground(hex: string): boolean {
  const h = hex.replace('#', '');
  if (h.length !== 6) return false;
  const r = parseInt(h.slice(0, 2), 16);
  const g = parseInt(h.slice(2, 4), 16);
  const b = parseInt(h.slice(4, 6), 16);
  return (r * 0.299 + g * 0.587 + b * 0.114) / 255 < 0.5;
}

/**
 * Abgeleitete Sekundärtöne für eine Oberfläche. Auf hellem Grund aus der
 * tatsächlichen Textfarbe gemischt (damit sie zur Markenfarbe passen), auf
 * dunklem Grund feste Weiß-Transparenzen — dort würde ein aus dunklem Text
 * gemischter Ton im Hintergrund verschwinden.
 */
export function surfaceTones(bgHex: string): {
  muted: string;
  border: string;
  soft: string;
} {
  const dark = isDarkBackground(bgHex);
  return {
    muted: dark
      ? 'rgba(255,255,255,0.6)'
      : 'color-mix(in srgb, var(--preview-text) 52%, transparent)',
    border: dark
      ? 'rgba(255,255,255,0.14)'
      : 'color-mix(in srgb, var(--preview-text) 14%, transparent)',
    soft: dark
      ? 'rgba(255,255,255,0.06)'
      : 'color-mix(in srgb, var(--preview-text) 4%, transparent)',
  };
}

/**
 * Schriftfarbe AUF der Primärfarbe (gefüllte CTA-Buttons). Stand im SCSS
 * früher hart auf #fff — das funktioniert nur, solange die Markenfarbe
 * dunkel ist. Weiß auf #FFC107 ergibt 1,7:1, WCAG AA verlangt 4,5:1.
 * Bei Gleichstand gewinnt Weiß (historisches Verhalten beibehalten).
 */
export function onPrimaryTextColor(primaryHex: string): string {
  return contrastRatio(primaryHex, FALLBACK_TEXT_LIGHT) >= contrastRatio(primaryHex, FALLBACK_TEXT_DARK)
    ? FALLBACK_TEXT_LIGHT
    : FALLBACK_TEXT_DARK;
}

/** Mischt zwei Hex-Farben linear (weightA = Anteil von hexA, 0–1). */
export function mixHex(hexA: string, hexB: string, weightA: number): string {
  const a = hexA.replace('#', '');
  const b = hexB.replace('#', '');
  if (a.length !== 6 || b.length !== 6) return hexA;
  const chan = (i: number): string => {
    const va = parseInt(a.slice(i, i + 2), 16);
    const vb = parseInt(b.slice(i, i + 2), 16);
    return Math.round(va * weightA + vb * (1 - weightA)).toString(16).padStart(2, '0');
  };
  return `#${chan(0)}${chan(2)}${chan(4)}`;
}

/** "#2563eb" → "37, 99, 235" (für rgba()-Verwendung im CSS). */
export function hexToRgbString(hex: string): string | null {
  const h = hex.replace('#', '');
  if (h.length !== 6) return null;
  return `${parseInt(h.slice(0, 2), 16)}, ${parseInt(h.slice(2, 4), 16)}, ${parseInt(h.slice(4, 6), 16)}`;
}

/** Zieht `amount` (0–255) von jedem Kanal ab, ohne unter 0 zu laufen. */
export function darkenHex(hex: string, amount: number): string {
  const h = hex.replace('#', '');
  const r = Math.max(0, parseInt(h.slice(0, 2), 16) - amount).toString(16).padStart(2, '0');
  const g = Math.max(0, parseInt(h.slice(2, 4), 16) - amount).toString(16).padStart(2, '0');
  const b = Math.max(0, parseInt(h.slice(4, 6), 16) - amount).toString(16).padStart(2, '0');
  return `#${r}${g}${b}`;
}

/**
 * Hellt `bgHex` schrittweise Richtung Weiß auf, bis `fgHex` darauf den
 * geforderten Kontrast erreicht — und liefert den ERSTEN Treffer, also die
 * kleinstmögliche Änderung. Basis für den "Kachel aufhellen"-Button im
 * Designer: Der Kunde behält seinen Farbton so weit wie möglich, statt auf
 * pauschales Weiß gesetzt zu werden.
 *
 * Gibt null zurück, wenn selbst reines Weiß nicht ausreicht — dann ist
 * Aufhellen die falsche Empfehlung (z. B. bei sehr heller Wunsch-Textfarbe)
 * und die UI darf den Button gar nicht erst anbieten.
 */
export function suggestLighterBackground(
  bgHex: string,
  fgHex: string,
  targetRatio: number = CONTRAST_TARGET_RATIO,
): string | null {
  if (!isHexColor(bgHex) || !isHexColor(fgHex)) return null;

  const onWhite = contrastRatio(FALLBACK_TEXT_LIGHT, fgHex);
  // Reicht selbst reines Weiß nicht einmal für die Mindestschwelle, hilft
  // Aufhellen grundsätzlich nicht — die UI blendet den Button dann aus.
  if (onWhite < CONTRAST_MIN_RATIO) return null;
  // Ist nur das Komfort-Ziel unerreichbar, wird auf die Mindestschwelle
  // zurückgefallen, statt dem Kunden gar keinen Vorschlag zu machen.
  const goal = onWhite >= targetRatio ? targetRatio : CONTRAST_MIN_RATIO;

  // Zweite Bedingung: Das Ergebnis muss auch als HELLE Fläche durchgehen.
  // Sonst kommt ein Ton heraus, der den Kontrast-Test zwar besteht, von
  // isDarkBackground() aber weiter als dunkel eingestuft wird — dann setzt
  // surfaceTones() weiße Sekundärtöne auf eine Kachel mit schwarzem
  // Haupttext. Das sah in der Vorschau aus wie ein zweiter Bug.
  const textIsDark = isDarkBackground(fgHex);

  // weight = Anteil Weiß. 2%-Schritte: fein genug, dass der ursprüngliche
  // Farbton so weit wie möglich erhalten bleibt.
  for (let step = 1; step <= 50; step++) {
    const candidate = mixHex(FALLBACK_TEXT_LIGHT, bgHex, step / 50);
    if (contrastRatio(candidate, fgHex) < goal) continue;
    // Nur relevant, wenn der Text dunkel ist und die Kachel deshalb hell
    // werden muss. Bei hellem Text gilt die Bedingung umgekehrt nicht.
    if (textIsDark && isDarkBackground(candidate)) continue;
    return candidate;
  }
  return FALLBACK_TEXT_LIGHT;
}
