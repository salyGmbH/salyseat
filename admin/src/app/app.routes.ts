import { Routes } from '@angular/router';
import { AdminLayoutComponent } from './layout/admin-layout/admin-layout.component';
import { DashboardComponent } from './pages/dashboard/dashboard.component';
import { StatistikenComponent } from './pages/statistiken/statistiken.component';
import { EinstellungenComponent } from './pages/einstellungen/einstellungen.component';
import { RestaurantPlanComponent } from './pages/restaurant-plan/restaurant-plan.component';
import { RaumComponent } from './pages/raum/raum.component';
import { RaumDetailComponent } from './pages/raum-detail/raum-detail.component';
import { LoginComponent } from './pages/login/login.component';
import { ForgotPasswordComponent } from './pages/forgot-password/forgot-password.component';
import { ResetPasswordComponent } from './pages/reset-password/reset-password.component';
import { SchichtplanungComponent } from './pages/schichtplanung/schichtplanung.component';
import { ZeiterfassungComponent } from './pages/zeiterfassung/zeiterfassung.component';
import { GutscheineComponent } from './pages/gutscheine/gutscheine.component';
import { HotelgaesteComponent } from './pages/hotelgaeste/hotelgaeste.component';
import { authGuard, guestGuard, planGuard, addonGuard } from './services/auth.guard';

export const routes: Routes = [
  // Öffentliche Login-Seite — für bereits eingeloggte User auf /dashboard umleiten
  {
    path: 'login',
    component: LoginComponent,
    canActivate: [guestGuard],
  },
  // Bewusst OHNE guestGuard: ein Reset-Link muss auch in einem Browser
  // funktionieren, in dem noch eine (fremde/alte) Sitzung offen ist.
  { path: 'forgot-password', component: ForgotPasswordComponent },
  { path: 'reset-password',  component: ResetPasswordComponent },
  // Alles darunter ist JWT-geschützt
  {
    path: '',
    component: AdminLayoutComponent,
    canActivate: [authGuard],
    children: [
      { path: '', redirectTo: 'dashboard', pathMatch: 'full' },
      { path: 'raum', component: RaumComponent },
      { path: 'raum/:id', component: RaumDetailComponent },
      { path: 'dashboard', component: DashboardComponent },
      { path: 'restaurant-plan', component: RestaurantPlanComponent },
      { path: 'restaurant-plan/:id', component: RestaurantPlanComponent },
      { path: 'statistiken', component: StatistikenComponent, canActivate: [planGuard('statistiken')] },
      { path: 'schichtplanung', component: SchichtplanungComponent, canActivate: [addonGuard('schichtplan')] },
      { path: 'zeiterfassung', component: ZeiterfassungComponent, canActivate: [addonGuard('schichtplan')] },
      { path: 'gutscheine', component: GutscheineComponent, canActivate: [addonGuard('vouchers')] },
      { path: 'hotelgaeste', component: HotelgaesteComponent, canActivate: [addonGuard('pms')] },
     {
  path: 'einstellungen',
  loadChildren: () =>
    import('./pages/einstellungen/einstellungen.routes')
      .then(m => m.EINSTELLUNGEN_ROUTES)
},
      { path: '**', redirectTo: 'dashboard' },
    ]
  }
];
