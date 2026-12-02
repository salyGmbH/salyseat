import { Component, computed, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule, NgForm } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { MatIconModule } from '@angular/material/icon';
import { HttpErrorResponse } from '@angular/common/http';
import { TranslateModule } from '@ngx-translate/core';
import { AuthService } from '../../services/auth.service';
import { ThemeService } from '../../services/theme.service';

/**
 * "Passwort vergessen": fordert einen Reset-Link an (POST /api/v1/auth/forgot-password).
 * Das Backend antwortet für bekannte und unbekannte Adressen gleich — die Seite
 * zeigt deshalb immer dieselbe Bestätigung und verrät nie, ob ein Konto existiert.
 */
@Component({
  selector: 'app-forgot-password',
  standalone: true,
  imports: [CommonModule, FormsModule, MatIconModule, TranslateModule, RouterLink],
  templateUrl: './forgot-password.component.html',
  // Gleiche Karte/Felder/Buttons wie der Login — kein zweiter Satz Styles.
  styleUrl: '../login/login.component.scss',
})
export class ForgotPasswordComponent {
  private readonly auth  = inject(AuthService);
  private readonly theme = inject(ThemeService);

  readonly logoSrc = computed(() =>
    this.theme.effective() === 'light' ? 'images/black-logo.png' : 'images/white-logo.png'
  );

  email = '';

  readonly loading = signal(false);
  readonly sent    = signal(false);
  readonly error   = signal<string | null>(null);

  onSubmit(form: NgForm): void {
    if (form.invalid || this.loading()) return;

    this.loading.set(true);
    this.error.set(null);

    this.auth.forgotPassword(this.email.trim()).subscribe({
      next: () => {
        this.loading.set(false);
        this.sent.set(true);
      },
      error: (err: HttpErrorResponse) => {
        this.loading.set(false);
        this.error.set(
          err.status === 422 ? 'forgot_page.error_invalid'
          : err.status === 429 ? 'forgot_page.error_rate'
          : 'forgot_page.error_generic',
        );
      },
    });
  }
}
