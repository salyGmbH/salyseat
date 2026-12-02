import { HttpInterceptorFn, HttpErrorResponse } from '@angular/common/http';
import { inject } from '@angular/core';
import { Router } from '@angular/router';
import { catchError, throwError } from 'rxjs';
import { AuthService } from './auth.service';

/**
 * Hängt das JWT als `Authorization: Bearer ...`-Header an jeden Request
 * an, der ans eigene Backend geht. Fliegt ein 401 zurück, wird die Session
 * geleert und auf die Login-Seite umgeleitet.
 */
export const authInterceptor: HttpInterceptorFn = (req, next) => {
  const auth   = inject(AuthService);
  const router = inject(Router);

  const token = auth.token();

  // Öffentliche Auth-Endpunkte ohne Bearer schicken. Ein alter/ungültiger Token
  // im localStorage würde sonst von der Firewall mit 401 abgelehnt, bevor der
  // Endpunkt überhaupt erreicht wird (z. B. Reset-Link nach abgelaufener Sitzung).
  const isAuthCall = /\/api\/v1\/auth\/(login|forgot-password|reset-password)/.test(req.url);

  const authReq = token && !isAuthCall
    ? req.clone({ setHeaders: { Authorization: `Bearer ${token}` } })
    : req;

  return next(authReq).pipe(
    catchError((err: HttpErrorResponse) => {
      if (err.status === 401 && !isAuthCall) {
        auth.logout();
        router.navigate(['/login']);
      }
      return throwError(() => err);
    }),
  );
};
