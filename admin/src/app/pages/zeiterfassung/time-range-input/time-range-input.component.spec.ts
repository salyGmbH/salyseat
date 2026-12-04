import { ComponentFixture, TestBed } from '@angular/core/testing';
import { SimpleChange } from '@angular/core';
import { TranslateModule } from '@ngx-translate/core';
import { TimeRangeInputComponent, parseTime } from './time-range-input.component';

describe('TimeRangeInputComponent', () => {
  let fixture: ComponentFixture<TimeRangeInputComponent>;
  let c: TimeRangeInputComponent;
  let start: string; let end: string;

  function init(s: string, e: string): void {
    c.start = s; c.end = e;
    c.ngOnChanges({ start: new SimpleChange(null, s, true), end: new SimpleChange(null, e, true) });
  }

  beforeEach(() => {
    TestBed.configureTestingModule({ imports: [TimeRangeInputComponent, TranslateModule.forRoot()] });
    fixture = TestBed.createComponent(TimeRangeInputComponent);
    c = fixture.componentInstance;
    c.startChange.subscribe(v => start = v);
    c.endChange.subscribe(v => end = v);
  });

  it('versteht gängige Uhrzeit-Schreibweisen', () => {
    expect(parseTime('17:30')).toBe(1050);
    expect(parseTime('17.30')).toBe(1050);
    expect(parseTime('1730')).toBe(1050);
    expect(parseTime('930')).toBe(570);
    expect(parseTime('9')).toBe(540);
    expect(parseTime('25')).toBeNull();
    expect(parseTime('17:60')).toBeNull();
    expect(parseTime('abc')).toBeNull();
  });

  it('legt Gehen auf den Folgetag, wenn die Uhrzeit vor Kommen liegt (Nachtschicht)', () => {
    init('2026-12-04T17:00', '2026-12-04T23:00');
    c.onText('out', '0230');
    expect(c.outOffset).toBe(1);
    expect(end).toBe('2026-12-05T02:30');
    expect(start).toBe('2026-12-04T17:00');
    expect(c.spanMinutes).toBe(9 * 60 + 30);
  });

  it('übernimmt eine Nachtschicht aus den Eingangsdaten', () => {
    init('2026-12-05T20:00', '2026-12-06T04:00');
    expect(c.outDay).toBe('2026-12-06');
    expect(c.spanMinutes).toBe(8 * 60);
  });

  it('verkürzt Altfälle über 24 Std. beim Öffnen NICHT stillschweigend', () => {
    init('2026-12-12T12:43', '2026-12-15T15:28');
    expect(c.outDay).toBe('2026-12-15');
    expect(c.spanMinutes).toBe(74 * 60 + 45); // 3 Tage 2:45 Std.
    expect(c.spanInvalid).toBeTrue();
  });

  it('zieht einen ungültigen Zeitraum beim Ändern der Uhrzeit auf den gleichen Tag', () => {
    init('2026-12-12T12:43', '2026-12-15T15:28');
    c.onText('out', '18:00');
    expect(end).toBe('2026-12-12T18:00');
    expect(c.spanInvalid).toBeFalse();
  });

  it('lässt einen gültigen Folgetag beim Ändern der Uhrzeit stehen', () => {
    init('2026-12-05T20:00', '2026-12-06T04:00');
    c.onText('out', '05:30');
    expect(end).toBe('2026-12-06T05:30');
  });

  it('verschiebt mit dem Tag von Kommen auch Gehen', () => {
    init('2026-12-05T20:00', '2026-12-06T04:00');
    c.moveDay(-1);
    expect(start).toBe('2026-12-04T20:00');
    expect(end).toBe('2026-12-05T04:00');
  });

  it('Tag von Gehen nie vor Kommen', () => {
    init('2026-12-05T09:00', '2026-12-05T17:00');
    c.moveOutDay(-1);
    expect(end).toBe('2026-12-05T17:00');
    c.moveOutDay(1);
    expect(end).toBe('2026-12-06T17:00');
  });

  it('gibt bei unlesbarer Uhrzeit nichts aus (Speichern bleibt aus)', () => {
    init('2026-12-05T09:00', '2026-12-05T17:00');
    c.onText('out', '17:7x');
    expect(end).toBe('');
    expect(c.spanMinutes).toBeNull();
  });

  it('Schnellwahl übernimmt Uhrzeit und Tag', () => {
    init('2026-12-05T18:00', '2026-12-05T23:00');
    c.pick(new Date(2026, 11, 6, 1, 30).toISOString());
    expect(end).toBe('2026-12-06T01:30');
  });
});
