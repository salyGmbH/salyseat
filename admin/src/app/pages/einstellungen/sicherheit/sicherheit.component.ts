import { Component, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule, NgForm } from '@angular/forms';
import { MatIconModule } from '@angular/material/icon';
import { HttpErrorResponse } from '@angular/common/http';
import { TranslateModule } from '@ngx-translate/core';
import { AuthService } from '../../../services/auth.service';

const MIN_LENGTH = 10;

/**
 * Eigenes Passwort ändern (POST /api/v1/auth/change-password). Keine eigene Seite
 * mehr, sondern als Abschnitt in Einstellungen → Login & Sicherheit eingebettet;
 * die alte Route /einstellungen/sicherheit leitet dorthin um.
 */
@Component({
  selector: 'app-sicherheit',
  standalone: true,
  imports: [CommonModule, FormsModule, MatIconModule, TranslateModule],
  templateUrl: './sicherheit.component.html',
  styleUrl: './sicherheit.component.scss'
})
export class SicherheitComponent {
  private readonly auth = inject(AuthService);

  currentPassword = '';
  newPassword     = '';
  repeatPassword  = '';

  readonly loading = signal(false);
  readonly success = signal(false);
  /** i18n-Schlüssel ODER fertiger Servertext (bei 422 vom Backend) */
  readonly error   = signal<{ key?: string; text?: string } | null>(null);

  onSubmit(form: NgForm): void {
    if (form.invalid || this.loading()) return;

    this.success.set(false);

    if (this.newPassword.length < MIN_LENGTH) {
      this.error.set({ key: 'security_page.too_short' });
      return;
    }
    if (this.newPassword !== this.repeatPassword) {
      this.error.set({ key: 'security_page.mismatch' });
      return;
    }

    this.loading.set(true);
    this.error.set(null);

    this.auth.changePassword(this.currentPassword, this.newPassword).subscribe({
      next: () => {
        this.loading.set(false);
        this.success.set(true);
        this.currentPassword = this.newPassword = this.repeatPassword = '';
        form.resetForm();
      },
      error: (err: HttpErrorResponse) => {
        this.loading.set(false);
        if (err.status === 422 && typeof err.error?.error === 'string') {
          this.error.set({ text: err.error.error });
        } else if (err.status === 429) {
          this.error.set({ key: 'security_page.error_rate' });
        } else {
          this.error.set({ key: 'security_page.error_generic' });
        }
      },
    });
  }
}
