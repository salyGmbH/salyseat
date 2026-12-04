import { Component, EventEmitter, Input, OnChanges, Output, SimpleChanges } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule } from '@ngx-translate/core';
import { localDateIso } from '../../../shared/local-date.util';

/**
 * Eingabe für Kommen/Gehen einer Stempelung (Korrigieren durch die Leitung).
 *
 * Statt zwei <input type="datetime-local"> (kleiner, browserabhängiger Picker):
 * je ein Tag mit Vor/Zurück und ein Uhrzeit-Feld, das auch "1730", "17.30"
 * oder "9" versteht (Tablet: Ziffernblock ohne Doppelpunkt).
 *
 * Der Tag von "Gehen" wird als Abstand zu "Kommen" geführt (outOffset) und
 * beim Laden aus den echten Daten übernommen — auch bei Altfällen über 24 Std.
 * (z. B. 08.08. → 15.08.). Bewusst NICHT "immer gleicher Tag oder Folgetag":
 * das hätte solche Einträge beim Öffnen stillschweigend auf wenige Stunden
 * verkürzt. Erst wenn jemand eine Uhrzeit ändert und das Ergebnis ungültig
 * wäre (Ende vor Beginn oder über 24 Std.), wird der Tag automatisch auf
 * "gleicher Tag/Folgetag" gesetzt — der Normalfall Nachtschicht ohne Klick.
 *
 * Ein- und Ausgabe: "YYYY-MM-DDTHH:mm" in lokaler Zeit. Ist eine Uhrzeit
 * unlesbar, wird '' ausgegeben → der Speichern-Knopf bleibt aus.
 */
@Component({
  selector: 'app-time-range-input',
  standalone: true,
  imports: [CommonModule, FormsModule, MatIconModule, TranslateModule],
  templateUrl: './time-range-input.component.html',
  styleUrl: './time-range-input.component.scss',
})
export class TimeRangeInputComponent implements OnChanges {
  @Input() start = '';
  @Input() end = '';
  /** Schnellwahl für "Gehen", z. B. die Angabe des Mitarbeiters (ISO-Zeitpunkt). */
  @Input() suggestions: { label: string; value: string }[] = [];

  @Output() startChange = new EventEmitter<string>();
  @Output() endChange   = new EventEmitter<string>();

  day = '';
  inText = '';
  outText = '';
  /** Tage zwischen Kommen und Gehen (0 = gleicher Tag). */
  outOffset = 0;
  private inMin: number | null = null;
  private outMin: number | null = null;
  private emittedStart = '';
  private emittedEnd = '';

  ngOnChanges(changes: SimpleChanges): void {
    // Nur übernehmen, was nicht von uns selbst kommt — sonst springt beim Tippen
    // der Text (z. B. "17" → "17:00") unter dem Cursor um.
    if (changes['start'] && this.start !== this.emittedStart) {
      this.day    = this.start.slice(0, 10);
      this.inMin  = parseTime(this.start.slice(11, 16));
      this.inText = formatTime(this.inMin);
    }
    if (changes['end'] && this.end !== this.emittedEnd) {
      this.outMin    = parseTime(this.end.slice(11, 16));
      this.outText   = formatTime(this.outMin);
      this.outOffset = this.day && this.end ? dayDiff(this.day, this.end.slice(0, 10)) : 0;
    }
  }

  get inValid(): boolean  { return this.inMin !== null; }
  get outValid(): boolean { return this.outMin !== null; }

  get outDay(): string {
    return shiftDay(this.day, this.outOffset);
  }

  /** Anwesenheit in Minuten (Pausen nicht abgezogen); null bei unlesbarer Uhrzeit. */
  get spanMinutes(): number | null {
    if (this.inMin === null || this.outMin === null || !this.day) return null;
    const a = toDate(this.day, this.inMin);
    const b = toDate(this.outDay, this.outMin);
    return Math.round((b.getTime() - a.getTime()) / 60_000);
  }

  /** Ende vor Beginn oder über 24 Std. — das Backend lehnt beides ab. */
  get spanInvalid(): boolean {
    const s = this.spanMinutes;
    return s !== null && (s <= 0 || s > 24 * 60);
  }

  dayLabel(iso: string): string {
    if (!iso) return '';
    const [y, m, d] = iso.split('-').map(Number);
    return new Date(y, m - 1, d).toLocaleDateString('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit' });
  }

  /** Tag von Kommen: Gehen wandert mit (Abstand bleibt). */
  moveDay(delta: number): void {
    this.day = shiftDay(this.day, delta);
    this.emit();
  }

  /** Tag von Gehen: nie vor den Tag von Kommen. */
  moveOutDay(delta: number): void {
    this.outOffset = Math.max(0, this.outOffset + delta);
    this.emit();
  }

  onText(which: 'in' | 'out', text: string): void {
    if (which === 'in') { this.inText = text;  this.inMin  = parseTime(text); }
    else                { this.outText = text; this.outMin = parseTime(text); }
    this.fixOutDay();
    this.emit();
  }

  /** Beim Verlassen des Felds die lesbare Form anzeigen ("1730" → "17:30"). */
  normalize(which: 'in' | 'out'): void {
    if (which === 'in'  && this.inMin  !== null) this.inText  = formatTime(this.inMin);
    if (which === 'out' && this.outMin !== null) this.outText = formatTime(this.outMin);
  }

  pick(value: string): void {
    const d = new Date(value);
    this.outMin    = d.getHours() * 60 + d.getMinutes();
    this.outText   = formatTime(this.outMin);
    this.outOffset = Math.max(0, dayDiff(this.day, localDateIso(d)));
    this.emit();
  }

  isPicked(value: string): boolean {
    const d = new Date(value);
    return this.end === `${localDateIso(d)}T${formatTime(d.getHours() * 60 + d.getMinutes())}`;
  }

  /** Nach Uhrzeit-Änderung: ungültigen Zeitraum auf gleichen Tag/Folgetag ziehen. */
  private fixOutDay(): void {
    if (this.inMin === null || this.outMin === null || !this.spanInvalid) return;
    this.outOffset = this.outMin > this.inMin ? 0 : 1;
  }

  private emit(): void {
    this.emittedStart = this.inMin !== null && this.day ? `${this.day}T${formatTime(this.inMin)}` : '';
    this.emittedEnd   = this.outMin !== null && this.day ? `${this.outDay}T${formatTime(this.outMin)}` : '';
    this.startChange.emit(this.emittedStart);
    this.endChange.emit(this.emittedEnd);
  }
}

/** "17:30", "17.30", "1730", "930", "9", "17" → Minuten ab Mitternacht; sonst null. */
export function parseTime(text: string): number | null {
  const t = (text ?? '').trim().replace(/\s+/g, '');
  let h: number, m: number;
  let match = /^(\d{1,2})[:.,h](\d{1,2})$/.exec(t);
  if (match) {
    h = +match[1]; m = +match[2];
    if (match[2].length === 1) m *= 10; // "17:3" → 17:30
  } else if (/^\d{1,2}$/.test(t)) {
    h = +t; m = 0;
  } else if (/^\d{3,4}$/.test(t)) {
    h = +t.slice(0, -2); m = +t.slice(-2);
  } else {
    return null;
  }
  if (h === 24 && m === 0) h = 0;
  return h < 24 && m < 60 ? h * 60 + m : null;
}

function formatTime(min: number | null): string {
  if (min === null) return '';
  return `${String(Math.floor(min / 60)).padStart(2, '0')}:${String(min % 60).padStart(2, '0')}`;
}

/** Kalendertage von a nach b (DST-sicher über UTC). */
function dayDiff(a: string, b: string): number {
  const utc = (iso: string) => { const [y, m, d] = iso.split('-').map(Number); return Date.UTC(y, m - 1, d); };
  return Math.round((utc(b) - utc(a)) / 86_400_000);
}

function toDate(day: string, min: number): Date {
  const [y, m, d] = day.split('-').map(Number);
  return new Date(y, m - 1, d, Math.floor(min / 60), min % 60);
}

function shiftDay(day: string, delta: number): string {
  const [y, m, d] = day.split('-').map(Number);
  return localDateIso(new Date(y, m - 1, d + delta));
}
