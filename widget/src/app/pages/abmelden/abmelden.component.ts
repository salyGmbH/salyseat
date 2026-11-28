import { Component, OnInit, inject, signal } from '@angular/core';
import { ActivatedRoute } from '@angular/router';
import { GuestUnsubscribeService } from '../../services/guest-unsubscribe.service';
import { ReservationsService } from '../../services/reservations.service';
import { WidgetDesignApplyService } from '../../services/widget-design-apply.service';

type AbState = 'loading' | 'success' | 'invalid';

/**
 * Abmelde-Seite für den "Hier abmelden"-Link aus der Rückgewinnungs-Mail (s.
 * SendGuestWinBackEmailsCommand). Rechtliche Grundlage der Mail ist die
 * Bestandskundenausnahme (§7 Abs. 3 UWG) — die verlangt einen jederzeit
 * kostenfrei nutzbaren Widerspruchsweg.
 *
 * Bewusst KEIN zusätzlicher Bestätigungs-Klick: die Abmeldung passiert sofort
 * beim Laden der Seite (ein Klick aus der Mail reicht). Kein Risiko durch
 * automatisches Vor-Abrufen von Links durch Mail-Scanner/Virenscanner, da die
 * eigentliche Änderung per JS-POST nach dem Laden der Angular-App passiert —
 * ein reiner GET-Prefetch des Mail-Clients auf die URL selbst lädt nur die
 * (leere) SPA-Shell, ohne den POST-Request auszulösen.
 */
@Component({
  selector: 'wdg-abmelden',
  standalone: true,
  imports: [],
  templateUrl: './abmelden.component.html',
  styleUrl: './abmelden.component.scss',
})
export class AbmeldenComponent implements OnInit {
  private readonly svc          = inject(GuestUnsubscribeService);
  private readonly reservations = inject(ReservationsService);
  private readonly route        = inject(ActivatedRoute);
  private readonly designApply  = inject(WidgetDesignApplyService);

  state     = signal<AbState>('loading');
  guestName = signal('');

  ngOnInit(): void {
    const guestId = this.route.snapshot.queryParamMap.get('id')  ?? '';
    const sig     = this.route.snapshot.queryParamMap.get('sig') ?? '';

    const publicKey = this.route.snapshot.queryParamMap.get('key');
    if (publicKey) {
      this.reservations.loadConfig(publicKey).subscribe(config => this.designApply.apply(config.widgetDesign));
    }

    if (!guestId || !sig) {
      this.state.set('invalid');
      return;
    }

    this.svc.confirm(guestId, sig).subscribe({
      next: res => {
        this.guestName.set(res.guestName);
        this.state.set('success');
      },
      error: () => this.state.set('invalid'),
    });
  }
}
