import { Component, Input } from '@angular/core';
import { CommonModule } from '@angular/common';
import { MatIconModule } from '@angular/material/icon';

@Component({
  selector: 'app-page-header',
  standalone: true,
  imports: [CommonModule, MatIconModule],
  templateUrl: './page-header.component.html',
  styleUrl: './page-header.component.scss'
})
export class PageHeaderComponent {
  @Input() title = '';
  @Input() subtitle = '';

  /**
   * Name des Material-Symbols vor dem Titel, z. B. 'settings'.
   * Leer lassen heißt: kein Symbol. Der Vorgabewert ist bewusst leer und nicht
   * etwa ein Platzhalter-Symbol — ein falsches Symbol ist irreführender als
   * gar keines.
   */
  @Input() icon = '';
}
