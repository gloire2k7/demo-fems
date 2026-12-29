import { Component, AfterViewInit, OnInit, HostListener, inject } from '@angular/core';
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
  menuOpen = false;
  scrolled = false;
  year = new Date().getFullYear();

  nav = [
    { href: '#features', label: 'Features' },
    { href: '#compliance', label: 'Compliance' },
    { href: '#how', label: 'How it works' },
    { href: '#roles', label: "Who it's for" },
    { href: '#faq', label: 'FAQ' },
  ];

  heroPoints = ['QR-tagged units', 'Automatic due-date reminders', 'Role-based access'];

  features = [
    { icon: 'qr-code', title: 'Inventory & QR labels', text: 'Register units by serial number, print branded labels with QR codes, and see type, capacity, expiry and status at a glance.' },
    { icon: 'clipboard-check', title: 'Inspections on schedule', text: 'Assign inspections to field inspectors, set recurring mandatory inspections per client, and record every result.' },
    { icon: 'package-check', title: 'Orders & allocation', text: 'Clients order by type and capacity. Admins approve fully or partially, and stock is allocated with labels generated automatically.' },
    { icon: 'wrench', title: 'Refills & servicing', text: 'Clients request refills, maintenance or inspections for their units and follow each request from scheduling to sign-off.' },
    { icon: 'map-pin', title: 'Every site, one view', text: 'Give each client multiple locations with GPS coordinates and know exactly which extinguisher hangs where.' },
    { icon: 'file-spreadsheet', title: 'Reports & audit trail', text: 'Export compliance, inventory and order reports as PDF or CSV. Every significant action is written to the activity log.' },
  ];

  complianceStates = [
    { label: 'Compliant', value: 72, color: 'bg-emerald-500', text: 'text-emerald-700', dot: 'bg-emerald-500' },
    { label: 'Due within 30 days', value: 14, color: 'bg-amber-400', text: 'text-amber-700', dot: 'bg-amber-400' },
    { label: 'Action required', value: 9, color: 'bg-orange-500', text: 'text-orange-700', dot: 'bg-orange-500' },
    { label: 'Non-compliant', value: 5, color: 'bg-[#E31837]', text: 'text-[#BB1529]', dot: 'bg-[#E31837]' },
  ];

  complianceChecks = [
    'Expiry and inspection dates tracked for every unit',
    'Reminders before deliveries, expiries and mandatory deadlines',
    'Inspectors record results in the field, linked to the unit',
    'One-click compliance report per company, ready for auditors',
  ];

  steps = [
    { icon: 'building-2', title: 'Register your company', text: 'Sign up with your organisation details in under two minutes.' },
    { icon: 'mail-check', title: 'Verify your email', text: 'Confirm your address with a one-time code so we know it’s really you.' },
    { icon: 'badge-check', title: 'Get approved', text: 'An administrator reviews your account and emails your sign-in details.' },
    { icon: 'shield-check', title: 'Stay compliant', text: 'Track units, request services, order stock and export reports any time.' },
  ];

  roles = [
    { icon: 'crown', title: 'Super Admin', text: 'Full control: users, permissions, every client, activity logs and system-wide reports.' },
    { icon: 'shield', title: 'Admin', text: 'Runs inventory, pricing, orders, client approvals, inspections and service requests day to day.' },
    { icon: 'hard-hat', title: 'Inspector', text: 'Works through assigned and mandatory inspections and records results on site.' },
    { icon: 'building', title: 'Client company', text: 'Sees its own units and sites, orders stock, requests servicing and downloads compliance reports.' },
  ];

  faqs = [
    { q: 'Who can create an account?', a: 'Any company can register. After you verify your email, an administrator reviews the registration and emails your sign-in details once it is approved.' },
    { q: 'Can we manage several sites?', a: 'Yes. Each company can add multiple locations with GPS coordinates and assign extinguishers to specific sites.' },
    { q: 'How do the QR codes work?', a: 'Every unit gets a printed label with a QR code. Scanning it opens that unit in FEMS — staff see the inventory record, clients see their own unit.' },
    { q: 'Can we export reports for audits?', a: 'Yes. Clients can download compliance, equipment and order reports for their company as PDF or CSV whenever they need them.' },
  ];

  ngOnInit() {
    this.isAuthed = !!this.auth.getUser();
  }

  ngAfterViewInit() {
    this.refreshIcons();
  }

  @HostListener('window:scroll')
  onScroll() {
    this.scrolled = window.scrollY > 8;
  }

  toggleMenu() {
    this.menuOpen = !this.menuOpen;
  }

  closeMenu() {
    this.menuOpen = false;
  }

  private refreshIcons() {
    setTimeout(() => lucide?.createIcons?.(), 0);
    setTimeout(() => lucide?.createIcons?.(), 150);
  }
}
