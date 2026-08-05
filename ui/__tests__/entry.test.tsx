// @vitest-environment jsdom
import { describe, it, expect, vi, beforeEach } from 'vitest';
import * as React from 'react';
import * as ReactDOMClient from 'react-dom/client';

// The vendored kit builds its client with axios.create() and reads the {traceId,data,status}
// envelope off response.data. Mock axios so createApiClient('/api/v1/oem-cert') returns a stub
// whose .get resolves enveloped payloads — no real network, session-authed shape preserved.
const envelope = (data: unknown) => ({ data: { traceId: 't-1', status: 'success', data } });

const get = vi.fn(async (path: string) => {
  if (path === '/overview')
    return envelope({
      certifications: [
        {
          id: 'cert-1',
          staff_id: 'staff-1',
          staff_name: 'Jane Tech',
          department: 'Service',
          certification_name: 'Hybrid Master Technician',
          brand: 'Toyota',
          issued_date: '2025-01-10',
          expiry_date: '2026-09-01',
          score: 92,
          status: 'current',
          days_remaining: 48,
          evidence: { id: 'doc-1', title: 'ASE Master', document_class: 'certificate', current_version: 2 },
        },
      ],
      stats: { total: 1, current: 1, expiringSoon: 0, expired: 0, pending: 0 },
      upcomingExpirations: [],
    });
  if (path === '/vault-documents')
    return envelope({
      documents: [{ id: 'doc-1', title: 'ASE Master', document_class: 'certificate', current_version: 2 }],
    });
  if (path === '/requirements')
    return envelope({
      requirements: [
        {
          id: 'req-1',
          brand: 'Toyota',
          certification_name: 'Master Sales Certification',
          description: 'Annual product knowledge cert',
          renewal_frequency_months: 12,
          min_passing_score: 80,
          required_training_hours: 8,
          training_module_key: 'TOYOTA_MASTER_SALES_V2',
          is_active: true,
        },
      ],
    });
  if (path.startsWith('/staff/'))
    return envelope({
      staff: { id: 'staff-1', name: 'Jane Tech', email: 'jane@rooftop.com', department: 'Service' },
      certifications: [
        {
          id: 'cert-1',
          certification_name: 'Hybrid Master Technician',
          brand: 'Toyota',
          issued_date: '2025-01-10',
          expiry_date: '2026-09-01',
          score: 92,
          notes: null,
          status: 'current',
          days_remaining: 48,
          evidence: { id: 'doc-1', title: 'ASE Master', document_class: 'certificate', current_version: 2 },
        },
        {
          id: 'cert-2',
          certification_name: 'Safety Systems Technician',
          brand: 'Toyota',
          issued_date: '2025-02-10',
          expiry_date: '2026-10-01',
          score: 88,
          notes: null,
          status: 'current',
          days_remaining: 78,
          evidence: null,
        },
      ],
    });
  return envelope({});
});

const put = vi.fn(async () => envelope({ id: 'cert-1' }));

vi.mock('axios', () => {
  const client = { get, post: vi.fn(), put, delete: vi.fn() };
  return { default: { create: () => client } };
});

// Import AFTER the mock is registered so the vendored kit picks up the stub.
const plugin = (await import('../entry')).default;

const host = {
  React,
  ReactDOM: ReactDOMClient,
  ui: {
    Card: ({ children }: any) => React.createElement('div', null, children),
    CardHeader: ({ children }: any) => React.createElement('div', null, children),
    CardContent: ({ children }: any) => React.createElement('div', null, children),
    CardTitle: ({ children }: any) => React.createElement('div', null, children),
    Badge: ({ children }: any) => React.createElement('span', null, children),
    Button: ({ children, onClick, disabled }: any) => React.createElement('button', { onClick, disabled }, children),
  },
};

const flush = () => new Promise((r) => setTimeout(r, 0));

async function waitFor<T>(check: () => T | null | undefined, tries = 50): Promise<T> {
  for (let i = 0; i < tries; i++) {
    const v = check();
    if (v) return v;
    await flush();
  }
  throw new Error('waitFor: condition never met');
}

beforeEach(() => {
  get.mockClear();
  put.mockClear();
});

async function gotoStaffShow(el: HTMLElement) {
  const link = await waitFor(() =>
    Array.from(el.querySelectorAll('span')).find((s) => s.textContent === 'Jane Tech' && s.style.cursor === 'pointer'),
  );
  (link as HTMLSpanElement).dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
  await waitFor(() => el.querySelector('[data-testid="oemcert-staff-show"]'));
}

describe('oem-cert esm entry', () => {
  it('exports a mount function that renders and returns cleanup', async () => {
    const el = document.createElement('div');
    expect(typeof plugin.mount).toBe('function');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-oem-cert', route: '' });
    await flush();
    expect(typeof cleanup).toBe('function');
    cleanup?.();
  });

  it('renders the index with stats from the mocked /overview envelope', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-oem-cert', route: '' });

    await waitFor(() => (el.textContent?.includes('Total Certifications') ? true : null));
    expect(el.querySelector('[data-testid="oemcert-index"]')).not.toBeNull();
    expect(el.textContent).toContain('Total Certifications');
    expect(el.textContent).toContain('Jane Tech');
    cleanup?.();
  });

  it('navigates to the Requirements list and renders a row', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-oem-cert', route: '' });

    const btn = await waitFor(() =>
      Array.from(el.querySelectorAll('button')).find((b) => b.textContent === 'Requirements'),
    );
    (btn as HTMLButtonElement).dispatchEvent(new window.MouseEvent('click', { bubbles: true }));

    await waitFor(() => el.querySelector('[data-testid="oemcert-requirements"]'));
    expect(el.querySelector('[data-testid="oemcert-requirements"]')).not.toBeNull();
    expect(el.textContent).toContain('Master Sales Certification');
    cleanup?.();
  });

  it('submits vaultDocumentId in the PUT body when a vault document is chosen from the picker', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-oem-cert', route: '' });

    await gotoStaffShow(el);

    // Pick a document on the unlinked cert's picker (cert-2 has evidence: null).
    const picker = (await waitFor(() =>
      el.querySelector('[data-testid="oemcert-vault-picker-cert-2"]'),
    )) as HTMLSelectElement;
    picker.value = 'doc-1';
    picker.dispatchEvent(new window.Event('change', { bubbles: true }));
    await flush();

    expect(put).toHaveBeenCalled();
    const lastCall = put.mock.calls[put.mock.calls.length - 1];
    expect(lastCall[0]).toBe('/certifications/cert-2');
    expect(lastCall[1]).toEqual({ vaultDocumentId: 'doc-1' });
    cleanup?.();
  });

  it('renders the certificate evidence affordance for a cert whose evidence is present, and none when null', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-oem-cert', route: '' });

    await gotoStaffShow(el);

    const affordances = await waitFor(() => {
      const found = el.querySelectorAll('[data-testid="oemcert-evidence"]');
      return found.length > 0 ? found : null;
    });
    // Two certs on file (cert-1 linked, cert-2 unlinked) → exactly one affordance.
    expect(affordances.length).toBe(1);
    expect(affordances[0].textContent).toContain('ASE Master');
    expect(affordances[0].textContent).toContain('v2');
    cleanup?.();
  });

  it('cleanup unmounts the tree', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-oem-cert', route: '' });
    await waitFor(() => (el.textContent?.includes('OEM Certifications') ? true : null));
    cleanup?.();
    await flush();
    expect(el.textContent).toBe('');
  });
});
