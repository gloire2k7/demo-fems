import { Component, AfterViewInit, OnInit, inject } from '@angular/core';
import { CommonModule } from '@angular/common';
import { RouterLink } from '@angular/router';
import { AuthService } from '../../auth.service';

declare const lucide: { createIcons: () => void } | undefined;

@Component({
  selector: 'app-landing',
  standalone: true,
  imports: [CommonModule, RouterLink],
  templateUrl: './landing.html',
  styleUrl: './landing.css',
})
export class LandingComponent implements OnInit, AfterViewInit {
  private auth = inject(AuthService);

  /** UI-only: swap the primary CTA when a session already exists. */
  isAuthed = false;
  year = new Date().getFullYear();

  features = [
    { icon: 'package', title: 'Inventory management', text: 'Track every extinguisher by serial and QR code — type, capacity, expiry, status and location, with bulk import.' },
    { icon: 'shield-check', title: 'Inspections & compliance', text: 'Assign inspections, record pressure, weight and seal checks, generate labels and stay ahead of due dates.' },
    { icon: 'shopping-bag', title: 'Orders & fulfilment', text: 'Clients browse the catalogue, add to cart and check out. Admins approve, allocate stock and mark delivered.' },
    { icon: 'wrench', title: 'Maintenance & services', text: 'Raise refill or service requests per unit and follow them through request, confirmation and completion.' },
    { icon: 'map-pin', title: 'Multi-location support', text: 'Give each client multiple sites with GPS coordinates and assign extinguishers to specific locations.' },
    { icon: 'sparkles', title: 'AI assistant', text: 'Ask questions about your inventory, compliance status and next actions in plain language.' },
  ];

  steps = [
    { n: '01', title: 'Register your company', text: 'Sign up with your organisation details. New accounts start pending review.' },
    { n: '02', title: 'Get approved & onboard sites', text: 'An administrator approves your account and your locations and units are added.' },
    { n: '03', title: 'Track, inspect, stay compliant', text: 'Run inspections, manage orders and export compliance reports whenever you need them.' },
  ];

  roles = [
    { icon: 'crown', title: 'Super Admin', text: 'Full system access — manage admins, every client, audit logs and system-wide reporting.' },
    { icon: 'shield', title: 'Admin', text: 'Run inventory, inspections, orders, clients, compliance and locations day to day.' },
    { icon: 'building-2', title: 'Company User', text: 'View your extinguishers, request services, shop for units and generate compliance reports.' },
  ];

  ngOnInit() {
    this.isAuthed = !!this.auth.getUser();
  }

  ngAfterViewInit() {
    setTimeout(() => lucide?.createIcons?.(), 0);
    setTimeout(() => lucide?.createIcons?.(), 150);
  }
}
