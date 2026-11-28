import { Component, OnInit, inject, signal } from '@angular/core';
import { ActivatedRoute } from '@angular/router';
import { ReservationsService } from '../../services/reservations.service';
import { WidgetDesignApplyService } from '../../services/widget-design-apply.service';

type StState = 'loading' | 'confirm' | 'cancelling' | 'success' | 'already' | 'invalid' | 'error';

/**
 * Storno-Seite für den "Reservierung stornieren"-Link aus der Bestätigungs-/
 * Erinnerungsmail (siehe SendConfirmationEmailHandler cancel_url). Analog zu
 * /bewertung aufgebaut, lädt aber zusätzlich per ?key= (Tenant-Public-Key,
 * hängt der Mail-Link mit an) das Tenant-Widget-Design und wendet es über
 * WidgetDesignApplyService an — sonst liefe die Seite auf den generischen
 * :root-Fallback-Farben statt der tatsächlichen Restaurant-Optik.
 */
@Component({
  selector: 'wdg-stornieren',
  standalone: true,
  imports: [],
  templateUrl: './stornieren.component.html',
  styleUrl: './stornieren.component.scss',
})
export class StornierenComponent implements OnInit {
  private readonly svc         = inject(ReservationsService);
  private readonly route       = inject(ActivatedRoute);
  private readonly designApply = inject(WidgetDesignApplyService);

  state        = signal<StState>('loading');
  venueName    = signal('');
  guestName    = signal('');
  startsAt     = signal('');
  partySize    = signal(0);
  errorMessage = signal('');

  private token = '';

  ngOnInit(): void {
    this.token = this.route.snapshot.queryParamMap.get('token') ?? '';

    const publicKey = this.route.snapshot.queryParamMap.get('key');
    if (publicKey) {
      this.svc.loadConfig(publicKey).subscribe(config => this.designApply.apply(config.widgetDesign));
    }

    if (!this.token) {
      this.state.set('invalid');
      return;
    }

    this.svc.getStatusByToken(this.token).subscribe({
      next: r => {
        this.venueName.set(r.venue_name);
        this.guestName.set(r.guest_name);
        this.startsAt.set(r.starts_at);
        this.partySize.set(r.party_size);
        this.state.set(r.status === 'cancelled' ? 'already' : 'confirm');
      },
      error: () => this.state.set('invalid'),
    });
  }

  formattedDate(): string {
    const iso = this.startsAt();
    if (!iso) return '';
    const [datePart, timePart] = iso.split('T');
    const [y, m, d] = datePart.split('-');
    return `${d}.${m}.${y}, ${timePart.slice(0, 5)} Uhr`;
  }

  confirmCancel(): void {
    if (this.state() !== 'confirm') return;
    this.state.set('cancelling');

    this.svc.cancelByToken(this.token).subscribe({
      next: () => this.state.set('success'),
      error: (err) => {
        const msg = err?.error?.error;
        if (typeof msg === 'string' && msg.includes('bereits storniert')) {
          this.state.set('already');
        } else {
          this.errorMessage.set(msg || 'Die Reservierung konnte nicht storniert werden. Bitte versuche es erneut.');
          this.state.set('error');
        }
      },
    });
  }
}