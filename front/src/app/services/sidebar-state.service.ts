import { Injectable, signal } from '@angular/core';

@Injectable({ providedIn: 'root' })
export class SidebarStateService {
  private readonly storageKey = 'fems-sidebar-collapsed';

  readonly collapsed = signal(readStorage(this.storageKey) === '1');
  readonly mobileOpen = signal(false);

  toggle() {
    this.collapsed.update(v => {
      const next = !v;
      writeStorage(this.storageKey, next ? '1' : '0');
      return next;
    });
  }

  openMobile() {
    this.mobileOpen.set(true);
  }

  closeMobile() {
    this.mobileOpen.set(false);
  }

  toggleMobile() {
    this.mobileOpen.update(v => !v);
  }
}

/** localStorage can be missing or throw (private browsing, blocked storage, tests). */
function readStorage(key: string): string | null {
  try {
    return globalThis.localStorage?.getItem(key) ?? null;
  } catch {
    return null;
  }
}

function writeStorage(key: string, value: string): void {
  try {
    globalThis.localStorage?.setItem(key, value);
  } catch {
    /* ignore: preference just won't persist */
  }
}
