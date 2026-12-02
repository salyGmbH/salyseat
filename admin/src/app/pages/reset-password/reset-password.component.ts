import { Component, OnInit, computed, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule, NgForm } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { MatIconModule } from '@angular/material/icon';
import { HttpErrorResponse } from '@angular/common/http';
import { TranslateModule } from '@ngx-translate/core';
import { AuthService } from '../../services/auth.service';
import { ThemeService } from '../../services/theme.service';

const MIN_LENGTH = 10;

/**
 * Ziel des Links aus der Reset-Mail: /reset-password#token=…
 *
 * Das Token steht im URL-Fragment (nicht in der Query), damit es weder an den
 * Server noch als Referer an Dritte geht. Es wird einmal gelesen und sofort aus
 * der Adressleiste entfernt (Verlauf, Screenshots, Bildschirmfreigabe).
 */
@Component({
  selector: 'app-reset-password',
  standalone: true,
  imports: [CommonModule, FormsModule, MatIconModule, TranslateModule, RouterLink],
  templateUrl: './reset-password.component.html',
  styleUrl: '../login/login.component.scss',
})
export class ResetPasswordComponent implements OnInit {
  private readonly auth   = inject(AuthService);
  private readonly route  = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly theme  = inject(ThemeService);

  readonly logoSrc = computed(() =>
    this.theme.effective() === 'light' ? 'images/black-logo.png' : 'images/white-logo.png'
  );

  private token: string | null = null;

  password  = '';
  password2 = '';

  readonly showPassword = signal(false);
  readonly loading      = signal(false);
  readonly done         = signal(false);
  readonly missingToken = signal(false);
  /** i18n-Schlüssel ODER fertiger Servertext (bei 422 vom Backend) */
  readonly error        = signal<{ key?: string; text?: string } | null>(null);

  ngOnInit(): void {
    this.token = new URLSearchParams(this.route.snapshot.fragment ?? '').get('token');
    this.missingToken.set(!this.token);

    if (this.token) {
      this.router.navigate([], { relativeTo: this.route, fragment: undefined, replaceUrl: true });
    }
  }

  togglePasswordVisibility(): void {
    this.showPassword.update(v => !v);
  }

  onSubmit(form: NgForm): void {
    if (form.invalid || this.loading() || !this.token) return;

    if (this.password.length < MIN_LENGTH) {
      this.error.set({ key: 'reset_page.too_short' });
      return;
    }
    if (this.password !== this.password2) {
      this.error.set({ key: 'reset_page.mismatch' });
      return;
    }

    this.loading.set(true);
    this.error.set(null);

    this.auth.resetPassword(this.token, this.password).subscribe({
      next: () => {
        this.loading.set(false);
        this.token = null;
        this.done.set(true);
      },
      error: (err: HttpErrorResponse) => {
        this.loading.set(false);
        if (err.status === 422 && typeof err.error?.error === 'string') {
          // Deutsche, endkundentaugliche Meldung vom Backend (z. B. "Link abgelaufen").
          this.error.set({ text: err.error.error });
        } else if (err.status === 429) {
          this.error.set({ key: 'reset_page.error_rate' });
        } else {
          this.error.set({ key: 'reset_page.error_generic' });
        }
      },
    });
  }
}
