// ESM single-bundle UI for the extracted vb-oem-cert plugin.
//
// Runtime model: React / ReactDOM / the host UI kit are injected via `host` at mount —
// this file NEVER `import`s react. The only things bundled into dist/entry.js are this
// code, the vendored @vctrs/plugin-ui client kit, and axios (pulled in by the kit).
// All chrome (DashboardLayout / PageContainer / Head) is dropped; the host provides it.
//
// Data layer: the vendored kit at ./plugin-ui/client.ts. `apiGet` unwraps the canonical
// {traceId,data,status} envelope; mutations use the axios instance directly so axios
// auto-attaches X-XSRF-TOKEN from the session cookie.
import { apiGet, createApiClient, ApiClientError } from './plugin-ui/client';

// PluginModule / Host are defined locally: the vendored client.ts does not export them
// (they lived in the kit's index, which was not vendored), and React must come from the
// host, so the Host type describes exactly what the loader passes to mount().
type Host = {
  React: typeof import('react');
  ReactDOM: typeof import('react-dom/client');
  ui: Record<string, any>;
};

type PluginModule = {
  mount(el: HTMLElement, host: Host, props: any): (() => void) | void;
};

// Internal navigation state (no URL router — list ↔ requirements ↔ staff detail is
// component state).
type View =
  | { name: 'index' }
  | { name: 'requirements' }
  | { name: 'staffShow'; id: string };

// One session-cookie-authed client for the whole plugin surface.
const api = createApiClient('/api/v1/oem-cert');

// ── Label / variant maps ported 1:1 from the source Inertia pages ──────────────
const CERT_STATUS_LABELS: Record<string, string> = {
  current: 'Current',
  expiring_soon: 'Expiring Soon',
  expired: 'Expired',
  pending: 'Pending',
};

// shadcn Badge variants, mirrored from the source StatusBadge helper.
function certStatusVariant(status: string): string {
  if (status === 'current') return 'default';
  if (status === 'expiring_soon') return 'secondary';
  if (status === 'expired') return 'destructive';
  return 'outline';
}

function titleize(v: string): string {
  return v.replace(/_/g, ' ');
}

function fmtDate(v?: string | null): string {
  if (!v) return '—';
  const d = new Date(v);
  return Number.isNaN(d.getTime()) ? '—' : d.toLocaleDateString();
}

const plugin: PluginModule = {
  mount(el, host, _props) {
    const R = host.React;
    const { Card, CardHeader, CardContent, CardTitle, Badge, Button } = host.ui;
    const root = host.ReactDOM.createRoot(el);

    // ── Inline SVG icons (self-bundled; no icon package) ─────────────────────────
    function IconCertificate() {
      return R.createElement(
        'svg',
        { width: 20, height: 20, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', strokeWidth: 2, strokeLinecap: 'round', strokeLinejoin: 'round' },
        R.createElement('circle', { cx: 12, cy: 8, r: 6 }),
        R.createElement('path', { d: 'M8.21 13.89L7 22l5-3 5 3-1.21-8.12' }),
      );
    }

    function IconArrowLeft() {
      return R.createElement(
        'svg',
        { width: 16, height: 16, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', strokeWidth: 2, strokeLinecap: 'round', strokeLinejoin: 'round' },
        R.createElement('path', { d: 'M19 12H5M12 19l-7-7 7-7' }),
      );
    }

    // ── Tiny query hook: apiGet over host.React (the kit's useApiQuery was omitted
    // because it imports its own React; we build the same shape on host.React). ──
    function useQuery<T>(path: string | null, deps: any[] = []) {
      const [data, setData] = R.useState<T | null>(null);
      const [error, setError] = R.useState<string | null>(null);
      const [loading, setLoading] = R.useState<boolean>(path !== null);

      R.useEffect(() => {
        if (path === null) {
          setLoading(false);
          return;
        }
        let alive = true;
        setLoading(true);
        apiGet<T>(path, api)
          .then((d) => {
            if (alive) {
              setData(d);
              setError(null);
            }
          })
          .catch((e) => alive && setError(e instanceof ApiClientError ? e.message : String(e)))
          .finally(() => alive && setLoading(false));
        return () => {
          alive = false;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
      }, [path, ...deps]);

      return { data, error, loading };
    }

    // ── Shared presentational bits ───────────────────────────────────────────────
    function PageHeader({ title, description, actions }: { title: string; description?: string; actions?: any }) {
      return R.createElement(
        'div',
        { style: { display: 'flex', alignItems: 'flex-start', justifyContent: 'space-between', gap: 16, flexWrap: 'wrap' } },
        R.createElement(
          'div',
          null,
          R.createElement(
            'div',
            { style: { display: 'flex', alignItems: 'center', gap: 8 } },
            R.createElement(IconCertificate, null),
            R.createElement('h1', { style: { fontSize: 24, fontWeight: 600, letterSpacing: '-0.01em' } }, title),
          ),
          description && R.createElement('p', { style: { fontSize: 14, opacity: 0.7, marginTop: 4 } }, description),
        ),
        actions && R.createElement('div', { style: { display: 'flex', gap: 8, flexWrap: 'wrap' } }, actions),
      );
    }

    function ErrorBanner({ error }: { error: string | null }) {
      if (!error) return null;
      return R.createElement('div', { 'data-testid': 'oemcert-error', style: { color: 'crimson', fontSize: 14, padding: '8px 0' } }, error);
    }

    function Loading() {
      return R.createElement('div', { style: { padding: 32, textAlign: 'center', fontSize: 14, opacity: 0.7 } }, 'Loading…');
    }

    function Empty({ text }: { text: string }) {
      return R.createElement('div', { style: { padding: 32, textAlign: 'center', fontSize: 14, opacity: 0.7 } }, text);
    }

    function NavButton({ label, onClick }: { label: string; onClick: () => void }) {
      return R.createElement(Button, { variant: 'outline', size: 'sm', onClick }, label);
    }

    function StatusBadge({ status }: { status: string }) {
      return R.createElement(Badge, { variant: certStatusVariant(status) }, CERT_STATUS_LABELS[status] ?? titleize(status));
    }

    // Days-until-expiry cell: null → em dash; past due / ≤30d red, ≤60d amber,
    // ≤90d yellow, else green (ported from the source DaysLeftCell).
    function DaysLeftCell({ days }: { days: number | null }) {
      if (days === null || days === undefined) return R.createElement('span', { style: { opacity: 0.6 } }, '—');
      if (days < 0) return R.createElement('span', { style: { color: '#dc2626', fontWeight: 500 } }, `${Math.abs(days)}d ago`);
      if (days <= 30) return R.createElement('span', { style: { color: '#dc2626', fontWeight: 500 } }, `${days}d`);
      if (days <= 60) return R.createElement('span', { style: { color: '#d97706', fontWeight: 500 } }, `${days}d`);
      if (days <= 90) return R.createElement('span', { style: { color: '#ca8a04', fontWeight: 500 } }, `${days}d`);
      return R.createElement('span', { style: { color: '#16a34a' } }, `${days}d`);
    }

    // Labeled form control used by the inline add-forms (mirrors the source Dialog
    // fields; the host provides no Input, so it is a styled native input/textarea).
    function LabeledInput({ label, value, onChange, type, placeholder, required, multiline }: any) {
      const control = multiline
        ? R.createElement('textarea', {
            value,
            onChange,
            placeholder,
            rows: 2,
            style: { padding: '8px 10px', border: '1px solid rgba(128,128,128,0.4)', borderRadius: 6, fontSize: 14, fontFamily: 'inherit', resize: 'vertical' },
          })
        : R.createElement('input', {
            type: type ?? 'text',
            value,
            onChange,
            placeholder,
            style: { padding: '8px 10px', border: '1px solid rgba(128,128,128,0.4)', borderRadius: 6, fontSize: 14 },
          });
      return R.createElement(
        'label',
        { style: { display: 'grid', gap: 4, fontSize: 14 } },
        R.createElement('span', { style: { fontWeight: 500 } }, required ? label + ' *' : label),
        control,
      );
    }

    function DetailRow({ label, value }: { label: string; value: any }) {
      return R.createElement(
        'div',
        { style: { display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 8 } },
        R.createElement('span', { style: { opacity: 0.6 } }, label),
        R.createElement('span', null, value),
      );
    }

    // Certificate/evidence affordance — renders the linked vault document summary
    // (SAFE_FIELDS only) from the enriched `evidence` object; null → nothing.
    function EvidenceLine({ evidence }: { evidence: any }) {
      if (!evidence) return null;
      return R.createElement(
        'span',
        { 'data-testid': 'oemcert-evidence', style: { fontSize: 12, opacity: 0.8, display: 'inline-flex', alignItems: 'center', gap: 6 } },
        R.createElement(IconCertificate, null),
        `Certificate: ${evidence.title} (v${evidence.current_version})`,
      );
    }

    // Manage-tier vault-document picker: links (or clears) the certificate PDF for a
    // cert via the existing PUT /certifications/{id} with `vaultDocumentId`. Degrades
    // to nothing when the host has no vault (empty document list), never errors.
    function VaultPicker({ certId, currentId, docs, onChanged }: { certId: string; currentId: string | null; docs: any[]; onChanged: () => void }) {
      // Hooks must run unconditionally before any early return (rules of hooks).
      const [saving, setSaving] = R.useState(false);
      const [saveError, setSaveError] = R.useState<string | null>(null);
      if (!docs || docs.length === 0) return null;
      function onSelect(e: any) {
        if (saving) return; // in-flight guard: ignore a second change while a PUT is pending.
        const val = e.target.value;
        setSaving(true);
        setSaveError(null);
        api
          .put('/certifications/' + certId, { vaultDocumentId: val === '' ? null : val })
          .then(() => onChanged())
          .catch((err: any) => {
            // Surface the failure: the controlled select reverts to currentId on this
            // re-render, and the user sees why nothing was saved.
            // eslint-disable-next-line no-console
            console.error('[vb-oem-cert] failed to link certificate', err);
            setSaveError('Could not save certificate link. Please try again.');
          })
          .finally(() => setSaving(false));
      }
      return R.createElement(
        'label',
        { style: { display: 'grid', gap: 4, fontSize: 12, borderTop: '1px solid rgba(128,128,128,0.2)', paddingTop: 8 } },
        R.createElement('span', { style: { opacity: 0.6 } }, 'Link certificate'),
        R.createElement(
          'select',
          {
            'data-testid': 'oemcert-vault-picker-' + certId,
            value: currentId ?? '',
            onChange: onSelect,
            disabled: saving,
            style: { padding: '6px 8px', border: '1px solid rgba(128,128,128,0.4)', borderRadius: 6, fontSize: 13, fontFamily: 'inherit', opacity: saving ? 0.6 : 1 },
          },
          R.createElement('option', { value: '' }, '— No certificate —'),
          docs.map((d: any) => R.createElement('option', { key: d.id, value: d.id }, `${d.title} (v${d.current_version})`)),
        ),
        saveError &&
          R.createElement('span', { 'data-testid': 'oemcert-vault-picker-error-' + certId, style: { color: 'crimson', fontSize: 11 } }, saveError),
      );
    }

    // ── Index (GET /overview) — was OemCert/Index ────────────────────────────────
    function Index({ nav }: { nav: (v: View) => void }) {
      const [reload, setReload] = R.useState(0);
      const { data, error, loading } = useQuery<{ certifications: any[]; stats: any; upcomingExpirations: any[] }>('/overview', [reload]);
      const certifications = data?.certifications ?? [];
      const stats = data?.stats;

      const [activeTab, setActiveTab] = R.useState<'all' | 'expiring_soon' | 'expired'>('all');
      const filtered = certifications.filter((c: any) => activeTab === 'all' || c.status === activeTab);

      const [formOpen, setFormOpen] = R.useState(false);
      const [staffName, setStaffName] = R.useState('');
      const [staffEmail, setStaffEmail] = R.useState('');
      const [department, setDepartment] = R.useState('');
      const [brand, setBrand] = R.useState('');
      const [certificationName, setCertificationName] = R.useState('');
      const [issuedDate, setIssuedDate] = R.useState('');
      const [expiryDate, setExpiryDate] = R.useState('');
      const [score, setScore] = R.useState('');
      const [submitting, setSubmitting] = R.useState(false);
      const [formError, setFormError] = R.useState<string | null>(null);

      const canSubmit = !!(staffName.trim() && certificationName.trim() && brand.trim());

      function submit() {
        if (!canSubmit || submitting) return;
        setSubmitting(true);
        setFormError(null);
        api
          .post('/certifications', {
            staffName: staffName.trim(),
            staffEmail: staffEmail.trim() || null,
            department: department.trim() || null,
            brand: brand.trim(),
            certificationName: certificationName.trim(),
            issuedDate: issuedDate || null,
            expiryDate: expiryDate || null,
            score: score !== '' ? Number(score) : null,
          })
          .then((r: any) => r.data.data)
          .then(() => {
            setStaffName('');
            setStaffEmail('');
            setDepartment('');
            setBrand('');
            setCertificationName('');
            setIssuedDate('');
            setExpiryDate('');
            setScore('');
            setFormOpen(false);
            setReload((n) => n + 1);
          })
          .catch((e: any) => setFormError(e?.response?.data?.error ?? String(e)))
          .finally(() => setSubmitting(false));
      }

      const statCards: [string, any, string?][] = stats
        ? [
            ['Total Certifications', stats.total],
            ['Current', stats.current, '#16a34a'],
            ['Expiring Soon', stats.expiringSoon, '#d97706'],
            ['Expired', stats.expired, '#dc2626'],
          ]
        : [];

      const filterTabs: [string, string][] = [
        ['all', 'All'],
        ['expiring_soon', 'Expiring Soon'],
        ['expired', 'Expired'],
      ];

      return R.createElement(
        'div',
        { 'data-testid': 'oemcert-index', style: { display: 'grid', gap: 16 } },
        R.createElement(PageHeader, {
          title: 'OEM Certifications',
          description: 'Track staff certifications, expiry dates, and compliance across all OEM brands.',
          actions: [
            R.createElement(NavButton, { key: 'req', label: 'Requirements', onClick: () => nav({ name: 'requirements' }) }),
            R.createElement(Button, { key: 'add', size: 'sm', onClick: () => setFormOpen((v) => !v) }, 'Add Certification'),
          ],
        }),
        R.createElement(ErrorBanner, { error }),
        loading
          ? R.createElement(Loading, null)
          : R.createElement(
              R.Fragment,
              null,
              R.createElement(
                'div',
                { style: { display: 'grid', gridTemplateColumns: 'repeat(auto-fit,minmax(160px,1fr))', gap: 12 } },
                statCards.map(([label, value, color]) =>
                  R.createElement(
                    Card,
                    { key: label },
                    R.createElement(CardHeader, null, R.createElement(CardTitle, { style: { fontSize: 14, fontWeight: 500, opacity: 0.7 } }, label)),
                    R.createElement(CardContent, null, R.createElement('div', { style: { fontSize: 24, fontWeight: 700, color } }, String(value ?? 0))),
                  ),
                ),
              ),
              formOpen &&
                R.createElement(
                  Card,
                  null,
                  R.createElement(CardHeader, null, R.createElement(CardTitle, { style: { fontSize: 16 } }, 'Add Certification')),
                  R.createElement(
                    CardContent,
                    { style: { display: 'grid', gap: 12 } },
                    R.createElement(LabeledInput, { label: 'Staff Member', required: true, value: staffName, onChange: (e: any) => setStaffName(e.target.value), placeholder: 'Jane Doe' }),
                    R.createElement(
                      'div',
                      { style: { display: 'grid', gridTemplateColumns: 'repeat(auto-fit,minmax(180px,1fr))', gap: 12 } },
                      R.createElement(LabeledInput, { label: 'Work Email', value: staffEmail, onChange: (e: any) => setStaffEmail(e.target.value), placeholder: 'jane@rooftop.com' }),
                      R.createElement(LabeledInput, { label: 'Department', value: department, onChange: (e: any) => setDepartment(e.target.value), placeholder: 'Sales' }),
                    ),
                    R.createElement(LabeledInput, { label: 'Brand', required: true, value: brand, onChange: (e: any) => setBrand(e.target.value), placeholder: 'Toyota' }),
                    R.createElement(LabeledInput, { label: 'Certification Name', required: true, value: certificationName, onChange: (e: any) => setCertificationName(e.target.value), placeholder: 'Master Sales Certification' }),
                    R.createElement(
                      'div',
                      { style: { display: 'grid', gridTemplateColumns: 'repeat(auto-fit,minmax(180px,1fr))', gap: 12 } },
                      R.createElement(LabeledInput, { label: 'Issued Date', type: 'date', value: issuedDate, onChange: (e: any) => setIssuedDate(e.target.value) }),
                      R.createElement(LabeledInput, { label: 'Expiry Date', type: 'date', value: expiryDate, onChange: (e: any) => setExpiryDate(e.target.value) }),
                    ),
                    R.createElement(LabeledInput, { label: 'Score', type: 'number', value: score, onChange: (e: any) => setScore(e.target.value), placeholder: '85' }),
                    formError && R.createElement('p', { style: { fontSize: 13, color: 'crimson' } }, formError),
                    R.createElement(
                      'div',
                      { style: { display: 'flex', gap: 8 } },
                      R.createElement(Button, { variant: 'ghost', size: 'sm', onClick: () => setFormOpen(false) }, 'Cancel'),
                      R.createElement(Button, { size: 'sm', onClick: submit, disabled: submitting || !canSubmit }, submitting ? 'Adding…' : 'Add Certification'),
                    ),
                  ),
                ),
              R.createElement(
                Card,
                null,
                R.createElement(
                  CardHeader,
                  null,
                  R.createElement(
                    'div',
                    { style: { display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 12, flexWrap: 'wrap' } },
                    R.createElement(CardTitle, { style: { fontSize: 16 } }, 'Staff Certifications'),
                    R.createElement(
                      'div',
                      { style: { display: 'flex', gap: 8 } },
                      filterTabs.map(([key, tabLabel]) =>
                        R.createElement(Button, { key, variant: activeTab === key ? 'default' : 'outline', size: 'sm', onClick: () => setActiveTab(key as any) }, tabLabel),
                      ),
                    ),
                  ),
                ),
                R.createElement(
                  CardContent,
                  { style: { padding: 0 } },
                  filtered.length === 0
                    ? R.createElement(Empty, { text: 'No certifications match this filter.' })
                    : R.createElement(
                        'table',
                        { style: { width: '100%', borderCollapse: 'collapse', fontSize: 14 } },
                        R.createElement(
                          'thead',
                          null,
                          R.createElement(
                            'tr',
                            { style: { textAlign: 'left', opacity: 0.7 } },
                            ['Staff Name', 'Certification', 'Brand', 'Expires', 'Days Left', 'Status'].map((h) =>
                              R.createElement('th', { key: h, style: { padding: 12, fontWeight: 500 } }, h),
                            ),
                          ),
                        ),
                        R.createElement(
                          'tbody',
                          null,
                          filtered.map((c: any) =>
                            R.createElement(
                              'tr',
                              { key: c.id, 'data-testid': 'oemcert-cert-row', style: { borderTop: '1px solid rgba(128,128,128,0.2)' } },
                              R.createElement(
                                'td',
                                { style: { padding: 12, fontWeight: 500 } },
                                c.staff_id
                                  ? R.createElement(
                                      'span',
                                      { style: { cursor: 'pointer', textDecoration: 'underline', textUnderlineOffset: 4 }, onClick: () => nav({ name: 'staffShow', id: c.staff_id }) },
                                      c.staff_name,
                                    )
                                  : c.staff_name,
                              ),
                              R.createElement(
                                'td',
                                { style: { padding: 12 } },
                                c.certification_name,
                                c.evidence && R.createElement('div', { style: { marginTop: 2 } }, R.createElement(EvidenceLine, { evidence: c.evidence })),
                              ),
                              R.createElement('td', { style: { padding: 12 } }, R.createElement(Badge, { variant: 'outline' }, c.brand)),
                              R.createElement('td', { style: { padding: 12, opacity: 0.7, whiteSpace: 'nowrap' } }, fmtDate(c.expiry_date)),
                              R.createElement('td', { style: { padding: 12 } }, R.createElement(DaysLeftCell, { days: c.days_remaining })),
                              R.createElement('td', { style: { padding: 12 } }, R.createElement(StatusBadge, { status: c.status })),
                            ),
                          ),
                        ),
                      ),
                ),
              ),
            ),
      );
    }

    // ── Requirements list + create (GET /requirements, POST /requirements) ───────
    function Requirements({ nav }: { nav: (v: View) => void }) {
      const [reload, setReload] = R.useState(0);
      const { data, error, loading } = useQuery<{ requirements: any[] }>('/requirements', [reload]);
      const items = data?.requirements ?? [];

      const [formOpen, setFormOpen] = R.useState(false);
      const [brand, setBrand] = R.useState('');
      const [certificationName, setCertificationName] = R.useState('');
      const [description, setDescription] = R.useState('');
      const [renewalFrequencyMonths, setRenewalFrequencyMonths] = R.useState('12');
      const [minPassingScore, setMinPassingScore] = R.useState('');
      const [requiredTrainingHours, setRequiredTrainingHours] = R.useState('');
      const [trainingModuleKey, setTrainingModuleKey] = R.useState('');
      const [submitting, setSubmitting] = R.useState(false);
      const [formError, setFormError] = R.useState<string | null>(null);

      const canSubmit = !!(brand.trim() && certificationName.trim());

      function submit() {
        if (!canSubmit || submitting) return;
        setSubmitting(true);
        setFormError(null);
        api
          .post('/requirements', {
            brand: brand.trim(),
            certificationName: certificationName.trim(),
            description: description.trim() || null,
            renewalFrequencyMonths: renewalFrequencyMonths !== '' ? Number(renewalFrequencyMonths) : null,
            minPassingScore: minPassingScore !== '' ? Number(minPassingScore) : null,
            requiredTrainingHours: requiredTrainingHours !== '' ? Number(requiredTrainingHours) : null,
            trainingModuleKey: trainingModuleKey.trim() || null,
          })
          .then((r: any) => r.data.data)
          .then(() => {
            setBrand('');
            setCertificationName('');
            setDescription('');
            setRenewalFrequencyMonths('12');
            setMinPassingScore('');
            setRequiredTrainingHours('');
            setTrainingModuleKey('');
            setFormOpen(false);
            setReload((n) => n + 1);
          })
          .catch((e: any) => setFormError(e?.response?.data?.error ?? String(e)))
          .finally(() => setSubmitting(false));
      }

      return R.createElement(
        'div',
        { 'data-testid': 'oemcert-requirements', style: { display: 'grid', gap: 16 } },
        R.createElement(PageHeader, {
          title: 'OEM Requirements',
          description: 'Certification requirements by brand, with renewal cadence and training expectations.',
          actions: [
            R.createElement(NavButton, { key: 'back', label: '← Certifications', onClick: () => nav({ name: 'index' }) }),
            R.createElement(Button, { key: 'add', size: 'sm', onClick: () => setFormOpen((v) => !v) }, 'Add Requirement'),
          ],
        }),
        R.createElement(ErrorBanner, { error }),
        formOpen &&
          R.createElement(
            Card,
            null,
            R.createElement(CardHeader, null, R.createElement(CardTitle, { style: { fontSize: 16 } }, 'Add Requirement')),
            R.createElement(
              CardContent,
              { style: { display: 'grid', gap: 12 } },
              R.createElement(
                'div',
                { style: { display: 'grid', gridTemplateColumns: 'repeat(auto-fit,minmax(180px,1fr))', gap: 12 } },
                R.createElement(LabeledInput, { label: 'Brand', required: true, value: brand, onChange: (e: any) => setBrand(e.target.value), placeholder: 'Toyota' }),
                R.createElement(LabeledInput, { label: 'Renewal Frequency (months)', type: 'number', value: renewalFrequencyMonths, onChange: (e: any) => setRenewalFrequencyMonths(e.target.value) }),
              ),
              R.createElement(LabeledInput, { label: 'Certification Name', required: true, value: certificationName, onChange: (e: any) => setCertificationName(e.target.value), placeholder: 'Master Sales Certification' }),
              R.createElement(LabeledInput, { label: 'Description', multiline: true, value: description, onChange: (e: any) => setDescription(e.target.value), placeholder: 'Brief description of this certification…' }),
              R.createElement(
                'div',
                { style: { display: 'grid', gridTemplateColumns: 'repeat(auto-fit,minmax(180px,1fr))', gap: 12 } },
                R.createElement(LabeledInput, { label: 'Min Passing Score (%)', type: 'number', value: minPassingScore, onChange: (e: any) => setMinPassingScore(e.target.value), placeholder: '80' }),
                R.createElement(LabeledInput, { label: 'Training Hours', type: 'number', value: requiredTrainingHours, onChange: (e: any) => setRequiredTrainingHours(e.target.value), placeholder: '8' }),
              ),
              R.createElement(LabeledInput, { label: 'Training Module Key', value: trainingModuleKey, onChange: (e: any) => setTrainingModuleKey(e.target.value), placeholder: 'TOYOTA_MASTER_SALES_V2' }),
              formError && R.createElement('p', { style: { fontSize: 13, color: 'crimson' } }, formError),
              R.createElement(
                'div',
                { style: { display: 'flex', gap: 8 } },
                R.createElement(Button, { variant: 'ghost', size: 'sm', onClick: () => setFormOpen(false) }, 'Cancel'),
                R.createElement(Button, { size: 'sm', onClick: submit, disabled: submitting || !canSubmit }, submitting ? 'Adding…' : 'Add Requirement'),
              ),
            ),
          ),
        R.createElement(
          Card,
          null,
          R.createElement(
            CardContent,
            { style: { padding: 0 } },
            loading
              ? R.createElement(Loading, null)
              : items.length === 0
                ? R.createElement(Empty, { text: 'No requirements defined yet. Add one to start tracking compliance.' })
                : R.createElement(
                    'table',
                    { style: { width: '100%', borderCollapse: 'collapse', fontSize: 14 } },
                    R.createElement(
                      'thead',
                      null,
                      R.createElement(
                        'tr',
                        { style: { textAlign: 'left', opacity: 0.7 } },
                        ['Brand', 'Certification Name', 'Renewal Frequency', 'Min Score', 'Training Hours', 'Training Module', 'Status'].map((h) =>
                          R.createElement('th', { key: h, style: { padding: 12, fontWeight: 500 } }, h),
                        ),
                      ),
                    ),
                    R.createElement(
                      'tbody',
                      null,
                      items.map((req: any) =>
                        R.createElement(
                          'tr',
                          { key: req.id, 'data-testid': 'oemcert-requirement-row', style: { borderTop: '1px solid rgba(128,128,128,0.2)' } },
                          R.createElement('td', { style: { padding: 12 } }, R.createElement(Badge, { variant: 'outline' }, req.brand)),
                          R.createElement(
                            'td',
                            { style: { padding: 12, fontWeight: 500 } },
                            req.certification_name,
                            req.description && R.createElement('p', { style: { fontSize: 12, opacity: 0.7, marginTop: 2 } }, req.description),
                          ),
                          R.createElement('td', { style: { padding: 12 } }, `${req.renewal_frequency_months} months`),
                          R.createElement('td', { style: { padding: 12 } }, req.min_passing_score != null ? `${req.min_passing_score}%` : '—'),
                          R.createElement('td', { style: { padding: 12 } }, req.required_training_hours ?? '—'),
                          R.createElement('td', { style: { padding: 12, opacity: 0.7 } }, req.training_module_key ?? '—'),
                          R.createElement(
                            'td',
                            { style: { padding: 12 } },
                            req.is_active
                              ? R.createElement(Badge, { variant: 'default' }, 'Active')
                              : R.createElement(Badge, { variant: 'secondary' }, 'Inactive'),
                          ),
                        ),
                      ),
                    ),
                  ),
          ),
        ),
      );
    }

    // ── StaffShow (GET /staff/{id}) — was OemCert/StaffDetail ─────────────────────
    function StaffShow({ id, nav }: { id: string; nav: (v: View) => void }) {
      const [reload, setReload] = R.useState(0);
      const { data, error, loading } = useQuery<{ staff: any; certifications: any[] }>('/staff/' + id, [reload]);
      // Vault documents eligible as certificate evidence (empty when the host has no
      // vault — the picker then hides itself). Read-only, tenant-scoped, SAFE_FIELDS.
      const { data: vaultData } = useQuery<{ documents: any[] }>('/vault-documents');
      const vaultDocs = Array.isArray(vaultData?.documents) ? vaultData!.documents : [];
      const staff = data?.staff;
      const certs = data?.certifications ?? [];

      const byBrand = certs.reduce((groups: Record<string, any[]>, cert: any) => {
        (groups[cert.brand] ??= []).push(cert);
        return groups;
      }, {} as Record<string, any[]>);

      return R.createElement(
        'div',
        { 'data-testid': 'oemcert-staff-show', style: { display: 'grid', gap: 16 } },
        R.createElement(
          Button,
          { variant: 'ghost', size: 'sm', onClick: () => nav({ name: 'index' }), style: { width: 'fit-content', display: 'inline-flex', alignItems: 'center', gap: 8 } },
          R.createElement(IconArrowLeft, null),
          'Back to Certifications',
        ),
        R.createElement(ErrorBanner, { error }),
        loading
          ? R.createElement(Loading, null)
          : staff &&
              R.createElement(
                R.Fragment,
                null,
                R.createElement(PageHeader, {
                  title: staff.name,
                  description: [staff.name, staff.department, staff.email].filter(Boolean).join(' · '),
                }),
                Object.keys(byBrand).length === 0
                  ? R.createElement(Empty, { text: 'No certifications on file for this staff member.' })
                  : Object.entries(byBrand).map(([brand, list]) =>
                      R.createElement(
                        'div',
                        { key: brand, style: { display: 'grid', gap: 12 } },
                        R.createElement('h2', { style: { fontSize: 16, fontWeight: 600 } }, brand),
                        R.createElement(
                          'div',
                          { style: { display: 'grid', gap: 12, gridTemplateColumns: 'repeat(auto-fit,minmax(260px,1fr))' } },
                          (list as any[]).map((cert: any) =>
                            R.createElement(
                              Card,
                              { key: cert.id },
                              R.createElement(
                                CardHeader,
                                null,
                                R.createElement(
                                  'div',
                                  { style: { display: 'flex', alignItems: 'flex-start', justifyContent: 'space-between', gap: 8 } },
                                  R.createElement(CardTitle, { style: { fontSize: 14, fontWeight: 600, lineHeight: 1.3 } }, cert.certification_name),
                                  R.createElement(StatusBadge, { status: cert.status }),
                                ),
                              ),
                              R.createElement(
                                CardContent,
                                { style: { display: 'grid', gap: 8, fontSize: 14 } },
                                R.createElement(DetailRow, { label: 'Issued', value: fmtDate(cert.issued_date) }),
                                R.createElement(DetailRow, { label: 'Expires', value: fmtDate(cert.expiry_date) }),
                                R.createElement(DetailRow, { label: 'Days Left', value: R.createElement(DaysLeftCell, { days: cert.days_remaining }) }),
                                R.createElement(DetailRow, {
                                  label: 'Score',
                                  value: cert.score != null ? R.createElement(Badge, { variant: 'outline' }, `${cert.score}%`) : '—',
                                }),
                                cert.notes &&
                                  R.createElement('p', { style: { fontSize: 12, opacity: 0.7, borderTop: '1px solid rgba(128,128,128,0.2)', paddingTop: 8 } }, cert.notes),
                                cert.evidence && R.createElement(EvidenceLine, { evidence: cert.evidence }),
                                R.createElement(VaultPicker, {
                                  certId: cert.id,
                                  currentId: cert.evidence?.id ?? null,
                                  docs: vaultDocs,
                                  onChanged: () => setReload((n) => n + 1),
                                }),
                              ),
                            ),
                          ),
                        ),
                      ),
                    ),
              ),
      );
    }

    // ── View router (component state only; no URL router) ────────────────────────
    function App() {
      const [view, setView] = R.useState<View>({ name: 'index' });
      const nav = (v: View) => setView(v);

      switch (view.name) {
        case 'requirements':
          return R.createElement(Requirements, { nav });
        case 'staffShow':
          return R.createElement(StaffShow, { id: view.id, nav });
        case 'index':
        default:
          return R.createElement(Index, { nav });
      }
    }

    root.render(R.createElement(App));
    return () => root.unmount();
  },
};

export default plugin;
