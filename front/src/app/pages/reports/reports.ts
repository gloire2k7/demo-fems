import { AfterViewInit, ChangeDetectorRef, Component, OnInit, inject } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { HttpClient } from '@angular/common/http';

declare const lucide: { createIcons: () => void } | undefined;

type ClientReportType = 'my_compliance' | 'my_units' | 'my_orders';

interface ReportOption {
  type: ClientReportType;
  title: string;
  description: string;
  icon: string;
  iconClass: string;
  supportsDates: boolean;
}

interface GeneratedReport {
  id: number;
  name: string;
  type: string;
  file_path: string;
  format: 'pdf' | 'csv';
  created_at: string;
}

/** Client portal: generate and download reports scoped to the client's own company. */
@Component({
  selector: 'app-reports',
  standalone: true,
  imports: [CommonModule, FormsModule],
  template: `
    <div class="client-page">
      <section class="client-hero">
        <div class="client-hero-inner">
          <p class="client-hero-eyebrow">Compliance</p>
          <h1 class="client-hero-title">Reports</h1>
          <p class="client-hero-sub">Generate compliance, equipment and order reports for your company.</p>
        </div>
      </section>

      <!-- Generate -->
      <section class="client-card p-6">
        <h2 class="text-lg font-semibold text-[#0B1437] mb-4">Generate a report</h2>

        <div class="grid gap-3 sm:grid-cols-3 mb-5">
          <button type="button" *ngFor="let o of options" (click)="selectType(o.type)"
            class="text-left rounded-xl border p-4 transition"
            [class.border-[#0B1437]]="selectedType === o.type"
            [class.ring-2]="selectedType === o.type"
            [class.ring-[#0B1437]/20]="selectedType === o.type"
            [class.border-slate-200]="selectedType !== o.type">
            <span class="w-10 h-10 rounded-lg flex items-center justify-center mb-3" [ngClass]="o.iconClass">
              <i [attr.data-lucide]="o.icon" class="w-5 h-5"></i>
            </span>
            <p class="font-semibold text-[#0B1437]">{{ o.title }}</p>
            <p class="text-sm text-slate-500 mt-1">{{ o.description }}</p>
          </button>
        </div>

        <div class="flex flex-wrap gap-4 items-end">
          <div>
            <label class="block text-sm font-medium text-slate-600 mb-1" for="report-format">Format</label>
            <select id="report-format" [(ngModel)]="format" class="client-input w-32">
              <option value="pdf">PDF</option>
              <option value="csv">CSV</option>
            </select>
          </div>
          <ng-container *ngIf="selected.supportsDates">
            <div>
              <label class="block text-sm font-medium text-slate-600 mb-1" for="report-from">From (optional)</label>
              <input id="report-from" type="date" [(ngModel)]="startDate" class="client-input" />
            </div>
            <div>
              <label class="block text-sm font-medium text-slate-600 mb-1" for="report-to">To (optional)</label>
              <input id="report-to" type="date" [(ngModel)]="endDate" class="client-input" />
            </div>
          </ng-container>
          <button type="button" class="client-btn-primary" (click)="generate()" [disabled]="generating">
            <i data-lucide="file-plus" class="w-5 h-5"></i>
            {{ generating ? 'Generating…' : 'Generate ' + format.toUpperCase() }}
          </button>
        </div>

        <p *ngIf="message" class="mt-4 text-sm px-3 py-2 rounded-lg"
          [class.bg-emerald-50]="!isError" [class.text-emerald-700]="!isError"
          [class.bg-red-50]="isError" [class.text-red-700]="isError">
          {{ message }}
          <a *ngIf="lastFile && !isError" [href]="lastFile" target="_blank" rel="noopener" class="underline font-semibold ml-1">Download now</a>
        </p>
      </section>

      <!-- History -->
      <section class="client-card p-5 flex flex-col sm:flex-row gap-4 sm:items-center">
        <div class="client-search flex-1 max-w-md">
          <i data-lucide="search" class="client-search-icon"></i>
          <input type="text" [(ngModel)]="search" placeholder="Search your reports…" class="client-input" />
        </div>
        <p class="text-sm text-slate-500">{{ total }} report{{ total === 1 ? '' : 's' }} generated</p>
      </section>

      <section *ngIf="loading" class="client-card client-empty">
        <p class="text-slate-500">Loading reports…</p>
      </section>

      <section id="report-list" class="space-y-4" *ngIf="!loading && filteredReports.length > 0">
        <article *ngFor="let r of filteredReports" class="client-card client-card--lift p-6 flex flex-col sm:flex-row sm:items-center gap-4">
          <span class="w-12 h-12 rounded-xl flex items-center justify-center shrink-0" [ngClass]="iconClassFor(r)">
            <i [attr.data-lucide]="iconFor(r)" class="w-6 h-6"></i>
          </span>
          <div class="flex-1 min-w-0">
            <h3 class="text-lg font-semibold text-[#0B1437]">{{ r.name }}</h3>
            <p class="text-sm text-slate-400 mt-2">{{ r.created_at | date: 'medium' }} · {{ r.format | uppercase }}</p>
          </div>
          <a class="client-btn-secondary shrink-0" [href]="r.file_path" target="_blank" rel="noopener">
            <i data-lucide="download" class="w-5 h-5"></i>
            Download {{ r.format | uppercase }}
          </a>
        </article>

        <div class="flex items-center justify-center gap-3" *ngIf="lastPage > 1">
          <button type="button" class="client-btn-secondary" (click)="load(page - 1)" [disabled]="page <= 1">Previous</button>
          <span class="text-sm text-slate-500">Page {{ page }} of {{ lastPage }}</span>
          <button type="button" class="client-btn-secondary" (click)="load(page + 1)" [disabled]="page >= lastPage">Next</button>
        </div>
      </section>

      <section *ngIf="!loading && filteredReports.length === 0" class="client-card client-empty">
        <div class="client-empty-icon">
          <i data-lucide="file-text" class="w-8 h-8"></i>
        </div>
        <p class="text-lg font-semibold text-[#0B1437]">{{ search ? 'No matching reports' : 'No reports yet' }}</p>
        <p class="text-base text-slate-500 mt-2 max-w-md mx-auto">
          {{ search ? 'Try a different search.' : 'Choose a report type above and click Generate.' }}
        </p>
      </section>
    </div>
  `,
})
export class Reports implements OnInit, AfterViewInit {
  private http = inject(HttpClient);
  private cdr = inject(ChangeDetectorRef);

  readonly options: ReportOption[] = [
    {
      type: 'my_compliance',
      title: 'Compliance status',
      description: 'Every unit with its compliance state and expiry date.',
      icon: 'shield-check',
      iconClass: 'bg-blue-50 text-blue-600',
      supportsDates: false,
    },
    {
      type: 'my_units',
      title: 'Equipment register',
      description: 'All your extinguishers grouped by location.',
      icon: 'clipboard-list',
      iconClass: 'bg-emerald-50 text-emerald-600',
      supportsDates: false,
    },
    {
      type: 'my_orders',
      title: 'Order history',
      description: 'Your orders with quantities, status and totals.',
      icon: 'shopping-cart',
      iconClass: 'bg-amber-50 text-amber-600',
      supportsDates: true,
    },
  ];

  selectedType: ClientReportType = 'my_compliance';
  format: 'pdf' | 'csv' = 'pdf';
  startDate = '';
  endDate = '';
  generating = false;
  message = '';
  isError = false;
  lastFile = '';

  reports: GeneratedReport[] = [];
  search = '';
  loading = true;
  page = 1;
  lastPage = 1;
  total = 0;

  get selected(): ReportOption {
    return this.options.find((o) => o.type === this.selectedType) ?? this.options[0];
  }

  get filteredReports(): GeneratedReport[] {
    const q = this.search.trim().toLowerCase();
    return q ? this.reports.filter((r) => r.name.toLowerCase().includes(q)) : this.reports;
  }

  ngOnInit() {
    this.load(1);
  }

  ngAfterViewInit() {
    this.refreshIcons();
  }

  selectType(type: ClientReportType) {
    this.selectedType = type;
    this.refreshIcons();
  }

  load(page: number) {
    this.loading = true;
    this.http.get<any>(`/api/reports?page=${Math.max(1, page)}`, { withCredentials: true }).subscribe({
      next: (res) => {
        this.reports = res.reports ?? [];
        this.page = Number(res.page) || 1;
        this.lastPage = Math.max(1, Number(res.last_page) || 1);
        this.total = Number(res.total) || 0;
        this.loading = false;
        this.cdr.detectChanges();
        this.refreshIcons();
      },
      error: () => {
        this.loading = false;
        this.cdr.detectChanges();
      },
    });
  }

  generate() {
    if (this.selected.supportsDates && this.startDate && this.endDate && this.startDate > this.endDate) {
      this.showMessage('The start date must be before the end date.', true);
      return;
    }
    this.generating = true;
    this.message = '';
    const body = new FormData();
    body.append('type', this.selectedType);
    body.append('format', this.format);
    if (this.selected.supportsDates && this.startDate && this.endDate) {
      body.append('start_date', this.startDate);
      body.append('end_date', this.endDate);
    }
    this.http.post<any>('/api/reports', body, { withCredentials: true }).subscribe({
      next: (res) => {
        this.generating = false;
        this.lastFile = res.report?.file_path ?? '';
        this.showMessage(res.message || 'Report generated.', false);
        this.load(1);
      },
      error: (err) => {
        this.generating = false;
        this.lastFile = '';
        this.showMessage(err.error?.message || 'Could not generate the report.', true);
      },
    });
  }

  iconFor(r: GeneratedReport): string {
    if (/order/i.test(r.type)) return 'shopping-cart';
    if (/compliance/i.test(r.type)) return 'shield-check';
    return 'clipboard-list';
  }

  iconClassFor(r: GeneratedReport): string {
    if (/order/i.test(r.type)) return 'bg-amber-50 text-amber-600';
    if (/compliance/i.test(r.type)) return 'bg-blue-50 text-blue-600';
    return 'bg-emerald-50 text-emerald-600';
  }

  private showMessage(text: string, isError: boolean) {
    this.message = text;
    this.isError = isError;
    this.cdr.detectChanges();
  }

  private refreshIcons() {
    setTimeout(() => {
      if (typeof lucide !== 'undefined') lucide.createIcons();
    }, 50);
  }
}
