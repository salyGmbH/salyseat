import { Component, inject } from '@angular/core';
import { RouterOutlet } from '@angular/router';
import { StaffIdPromptComponent } from './shared/staff-id-prompt/staff-id-prompt.component';
import { StaffIdCheckService } from './services/staff-id-check.service';

@Component({
  selector: 'app-root',
  standalone: true,
  imports: [RouterOutlet, StaffIdPromptComponent],
  templateUrl: './app.component.html',
  styleUrl: './app.component.scss'
})
export class AppComponent {
  title = 'salyseat-admin';

  readonly staffIdCheck = inject(StaffIdCheckService);
}
