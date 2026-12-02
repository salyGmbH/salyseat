import { Component, inject, signal, HostListener } from '@angular/core';
import { CommonModule } from '@angular/common';
import { MatIconModule } from '@angular/material/icon';
import { Router } from '@angular/router';
import { forkJoin } from 'rxjs';
import { TranslateModule } from '@ngx-translate/core';
import { NotizenStateService } from '../../services/notizen-state.service';
import { NotizenService, Notiz } from '../../services/notizen.service';

@Component({
  selector: 'app-notiz-float',
  standalone: true,
  imports: [CommonModule, MatIconModule, TranslateModule],
  templateUrl: './notiz-float.component.html',
  styleUrl: './notiz-float.component.scss',
})
export class NotizFloatComponent {
  readonly state = inject(NotizenStateService);
  private readonly svc   = inject(NotizenService);
  private readonly router = inject(Router);

  /** Escape schließt das Float-Panel — aber nur, wenn es offen ist, und dann
   *  soll kein weiterer Escape-Handler mehr drankommen.
   *
   *  Beide Handler hängen am `document`: dieser hier wird als erster
   *  registriert, weil <app-notiz-float> im Layout steht und damit vor der
   *  gerouteten Seite entsteht. Die Notizenseite prüft zwar "Panel offen? dann
   *  nichts tun", sah aber immer schon `false`, weil wir hier bereits
   *  geschlossen hatten. Ein Escape schloss so Panel und Dialog gleichzeitig.
   *  stopImmediatePropagation() hält die übrigen document-Listener auf. */
  @HostListener('document:keydown.escape', ['$event'])
  onEsc(e: Event): void {
    if (!this.state.panelOpen()) return;
    this.state.closePanel();
    e.stopImmediatePropagation();
  }

  colorClass(n: Notiz): string {
    return `nf-note--${n.color}`;
  }

  /** ngx-translate kennt keine Pluralregeln, deshalb zwei Schlüssel und die
   *  Entscheidung hier. Vorher stand im Tooltip bei genau einer Notiz
   *  "1 offene Notizen für heute". */
  get titleKey(): string {
    return this.state.openCount() === 1
      ? 'notizen.float_title_one'
      : 'notizen.float_title_many';
  }

  /** Läuft "Alle gelesen" gerade? Sperrt den Knopf, damit ein zweiter Klick
   *  nicht eine zweite Runde Requests auf dieselben Notizen auslöst. */
  readonly markingAll = signal(false);

  markOne(id: string): void {
    // setDone(true) statt eines Toggles: das Panel listet ohnehin nur offene
    // Notizen, und ein Retry setzt damit nichts versehentlich zurück.
    this.svc.setDone(id, true).subscribe({
      next:  () => this.state.notifyChanged(),
      error: () => this.state.notifyChanged(),   // Anzeige wieder mit dem Serverstand abgleichen
    });
  }

  markAll(): void {
    const open = this.state.unreadToday();
    if (open.length === 0) { this.state.closePanel(); return; }
    if (this.markingAll()) return;

    this.markingAll.set(true);
    // forkJoin statt eines Zählers in den next-Handlern: der zählte nur bei
    // Erfolg hoch, ein einziger fehlgeschlagener Request ließ das Panel
    // dauerhaft offen stehen, ohne dass etwas darauf hinwies.
    forkJoin(open.map(n => this.svc.setDone(n.id, true))).subscribe({
      next: () => {
        this.markingAll.set(false);
        this.state.notifyChanged();
        this.state.closePanel();
      },
      error: () => {
        // Teilweise durchgelaufen ist möglich — neu laden zeigt, was blieb.
        this.markingAll.set(false);
        this.state.notifyChanged();
      },
    });
  }

  goToNotizen(): void {
    this.state.closePanel();
    this.router.navigate(['/einstellungen/notizen']);
  }
}
