import { Component, inject, signal, OnInit } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { MatIconModule } from '@angular/material/icon';
import { TranslateModule } from '@ngx-translate/core';
import {
  OpeningHoursService,
  DayHours,
  SpecialClosing,
  CreateSpecialClosingDto,
} from '../../../services/opening-hours.service';
import { OpenDatePickerDirective } from '../../../shared/directives/open-date-picker.directive';
import { localDateIso } from '../../../shared/local-date.util';
import { StaffIdCheckService } from '../../../services/staff-id-check.service';
import { AuditHistoryComponent } from '../../../shared/audit-history/audit-history.component';

interface BreakRow { from: string; to: string; }

interface DayRow {
  weekday: number;
  label: string;
  open: boolean;
  open_time: string;
  close_time: string;
  breaks: BreakRow[];
}

interface NewClosing {
  date_from: string;
  date_to: string;
  reason: string;
  full_day: boolean;
  open_time: string;
  close_time: string;
}

const WEEKDAY_KEYS = ['common.days_long.mon','common.days_long.tue','common.days_long.wed','common.days_long.thu','common.days_long.fri','common.days_long.sat','common.days_long.sun'];

@Component({
  selector: 'app-oeffnungszeiten',
  standalone: true,
  imports: [CommonModule, FormsModule, MatIconModule, TranslateModule, OpenDatePickerDirective, AuditHistoryComponent],
  templateUrl: './oeffnungszeiten.component.html',
  styleUrl: './oeffnungszeiten.component.scss',
})
export class OeffnungszeitenComponent implements OnInit {
  private readonly ohService = inject(OpeningHoursService);
  private readonly staffIdCheck = inject(StaffIdCheckService);

  /** Lädt den Verlauf (Audit-Trail) nach jeder Änderung neu. */
  readonly historyReload = signal(0);

  // ── Info-Panels ───────────────────────────────────────────────────────────
  infoOh  = signal(false); // Öffnungszeiten
  infoSc  = signal(false); // Sonderöffnungen

  // ── Opening hours ─────────────────────────────────────────────────────────
  days        = signal<DayRow[]>([]);
  loadingDays = signal(false);
  savingDays  = signal(false);
  savedDays   = signal(false);

  // ── Special closings ──────────────────────────────────────────────────────
  closings        = signal<SpecialClosing[]>([]);
  loadingClosings = signal(false);
  showAddForm     = signal(false);
  savingClosing   = signal(false);

  newClosing: NewClosing = this.emptyClosing();

  ngOnInit(): void {
    this.loadHours();
    this.loadClosings();
  }

  // ── Load ──────────────────────────────────────────────────────────────────

  private loadHours(): void {
    this.loadingDays.set(true);
    this.ohService.getHours().subscribe({
      next: data => {
        this.days.set(data.map(d => this.toDayRow(d)));
        this.loadingDays.set(false);
      },
      error: () => this.loadingDays.set(false),
    });
  }

  private loadClosings(): void {
    this.loadingClosings.set(true);
    this.ohService.getSpecialClosings().subscribe({
      next: data => {
        this.closings.set(data);
        this.loadingClosings.set(false);
      },
      error: () => this.loadingClosings.set(false),
    });
  }

  // ── Days editing ──────────────────────────────────────────────────────────

  toggleDay(day: DayRow): void {
    day.open = !day.open;
    if (!day.open) { day.breaks = []; }
    this.days.update(d => [...d]);
  }

  addBreak(day: DayRow): void {
    day.breaks = [...day.breaks, { from: '', to: '' }];
    this.days.update(d => [...d]);
  }

  removeBreak(day: DayRow, idx: number): void {
    day.breaks = day.breaks.filter((_, i) => i !== idx);
    this.days.update(d => [...d]);
  }

  saveHours(): void {
    const payload: DayHours[] = this.days().map(d => ({
      weekday:    d.weekday,
      open:       d.open,
      open_time:  d.open ? d.open_time  || null : null,
      close_time: d.open ? d.close_time || null : null,
      breaks:     d.open ? d.breaks.filter(b => b.from && b.to) : [],
    }));

    this.savingDays.set(true);
    this.staffIdCheck.run('opening_hours_save', performedBy => {
      this.ohService.saveHours(payload, performedBy?.employeeNumber).subscribe({
        next: () => {
          this.historyReload.update(n => n + 1);
          this.savingDays.set(false);
          this.savedDays.set(true);
          setTimeout(() => this.savedDays.set(false), 2500);
        },
        error: () => this.savingDays.set(false),
      });
    }, () => this.savingDays.set(false));
  }

  // ── Special closings ──────────────────────────────────────────────────────

  openAddForm(): void {
    this.newClosing = this.emptyClosing();
    this.showAddForm.set(true);
  }

  cancelAdd(): void {
    this.showAddForm.set(false);
  }

  createClosing(): void {
    const dto: CreateSpecialClosingDto = {
      date_from: this.newClosing.date_from,
      date_to:   this.newClosing.date_to,
      full_day:  this.newClosing.full_day,
    };
    if (this.newClosing.reason.trim()) dto.reason = this.newClosing.reason.trim();
    if (!this.newClosing.full_day) {
      dto.open_time  = this.newClosing.open_time;
      dto.close_time = this.newClosing.close_time;
    }

    this.savingClosing.set(true);
    this.staffIdCheck.run('opening_hours_save', performedBy => {
      this.ohService.createSpecialClosing(dto, performedBy?.employeeNumber).subscribe({
        next: sc => {
          this.closings.update(list => [...list, sc]);
          this.showAddForm.set(false);
          this.savingClosing.set(false);
          this.historyReload.update(n => n + 1);
        },
        error: () => this.savingClosing.set(false),
      });
    }, () => this.savingClosing.set(false));
  }

  deleteClosing(id: string): void {
    this.staffIdCheck.run('opening_hours_save', performedBy => {
      this.ohService.deleteSpecialClosing(id, performedBy?.employeeNumber).subscribe({
        next: () => {
          this.closings.update(list => list.filter(c => c.id !== id));
          this.historyReload.update(n => n + 1);
        },
      });
    });
  }

  // ── Helpers ───────────────────────────────────────────────────────────────

  private toDayRow(d: DayHours): DayRow {
    return {
      weekday:    d.weekday,
      label:      WEEKDAY_KEYS[d.weekday] ?? `common.days_long.mon`,
      open:       d.open,
      open_time:  d.open_time  ?? '08:00',
      close_time: d.close_time ?? '22:00',
      breaks:     (d.breaks ?? []).map(b => ({ from: b.from, to: b.to })),
    };
  }

  private emptyClosing(): NewClosing {
    const today = localDateIso();
    return { date_from: today, date_to: today, reason: '', full_day: true, open_time: '08:00', close_time: '22:00' };
  }

  trackByWeekday(_: number, d: DayRow): number { return d.weekday; }
  trackById(_: number, c: SpecialClosing): string { return c.id; }
  trackByIdx(i: number): number { return i; }

  formatDate(s: string): string {
    const [y, m, d] = s.split('-');
    return `${d}.${m}.${y}`;
  }
}
