import { inject } from '@angular/core';
import { CanActivateFn, Router } from '@angular/router';
import { AuthService } from '../auth.service';

/** Require an authenticated session, otherwise bounce to sign-in (remembering where to come back to). */
export const authGuard: CanActivateFn = (_route, state) => {
  const auth = inject(AuthService);
  const router = inject(Router);
  if (auth.getUser()) {
    return true;
  }
  return router.createUrlTree(['/signin'], { queryParams: { returnUrl: state.url } });
};

/**
 * Permission-driven route guard. Reads `data.anyOf` (a list of permission keys)
 * and allows access when the user holds at least one of them. Super Admin always
 * passes (handled inside AuthService.hasPermission). Unauthorized users are sent
 * back to the dashboard rather than seeing a blank/forbidden page.
 */
export const permissionGuard: CanActivateFn = (route, state) => {
  const auth = inject(AuthService);
  const router = inject(Router);

  if (!auth.getUser()) {
    return router.createUrlTree(['/signin'], { queryParams: { returnUrl: state.url } });
  }

  const anyOf: string[] = (route.data?.['anyOf'] as string[]) ?? [];
  if (anyOf.length === 0 || anyOf.some((p) => auth.hasPermission(p))) {
    return true;
  }

  router.navigate(['/dashboard']);
  return false;
};

/**
 * Target of the QR code printed on every unit label: /unit/:id.
 * Sends staff to the inventory view and clients to their own unit view.
 */
export const unitRedirectGuard: CanActivateFn = (route) => {
  const auth = inject(AuthService);
  const router = inject(Router);
  const id = route.paramMap.get('id') ?? '';
  if (auth.hasPermission('inventory.view')) {
    return router.createUrlTree(['/admin-view-extinguisher', id]);
  }
  if (auth.hasPermission('extinguishers.view')) {
    return router.createUrlTree(['/view-extinguisher', id]);
  }
  return router.createUrlTree(['/dashboard']);
};
