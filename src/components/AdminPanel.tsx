import React, { useEffect, useMemo, useState } from 'react';
import {
  ArrowLeft,
  Award,
  BookOpen,
  Check,
  Database,
  Download,
  FileCheck2,
  FileDown,
  Inbox,
  LayoutDashboard,
  LogOut,
  Moon,
  Plus,
  RefreshCw,
  Search,
  ShieldCheck,
  Sun,
  Trash2,
  UserPlus,
  Users,
} from 'lucide-react';
import { DMI_BRAND_MARK } from '../data/brandAssets';
import { ASSESSOR_TEAM, INSTITUTION_INFO } from '../data/seedData';
import type {
  AdminRecord,
  Certificate,
  CertificateStatus,
  Inquiry,
  InquiryStatus,
  Program,
  ProgramCategory,
  ProgramScheme,
  Registration,
  RegistrationStatus,
} from '../types/domain';
import {
  addYearsIso,
  certDigest,
  formatIndonesianDate,
  formatRupiah,
  groupHash,
  isValidCertificateId,
  toRegistrationsCsv,
} from '../utils/crypto';
import { formatLocalIsoDate } from '../utils/dummyAdminAuth';
import { exportCertificatePdf } from '../utils/certificateExport';
import {
  computeNextCertificateId,
  inferSchemeRegCode,
  mergeAssessorOptions,
} from '../utils/certificateTemplate';

const CUSTOM_ASSESSORS_STORAGE_KEY = 'dmi_custom_assessors_v1';
const CUSTOM_ASSESSOR_VALUE = '__CUSTOM_ASSESSOR__';

type AdminTab = 'overview' | 'registrations' | 'catalog' | 'certificates' | 'inbox';

interface AdminPanelProps {
  mode: 'live' | 'sandbox';
  theme: 'light' | 'dark';
  onToggleTheme: () => void;
  adminEmail: string;
  adminUid: string;
  programs: Program[];
  programsSynced: boolean;
  registrations: Registration[];
  certificates: Certificate[];
  inquiries: Inquiry[];
  admins: AdminRecord[];
  onExitAdmin: () => void;
  onLogout: () => Promise<void>;
  onOpenPublicVerify: (certId: string) => void;
  onUpdateRegistration: (regCode: string, status: RegistrationStatus, adminNote: string) => Promise<void>;
  onSaveProgram: (program: Program, isNew: boolean) => Promise<void>;
  onDeleteProgram: (programId: string) => Promise<void>;
  onSeedPrograms: () => Promise<void>;
  onIssueCertificate: (input: {
    certId: string;
    holder: string;
    scheme: string;
    unitGroup: string;
    issued: string;
    assessor: string;
    regBnsp: string;
  }) => Promise<Certificate>;
  onToggleCertificateStatus: (certId: string, nextStatus: CertificateStatus) => Promise<void>;
  onUpdateInquiryStatus: (id: string, status: InquiryStatus) => Promise<void>;
  onAddAdmin: (input: { uid: string; email: string; label: string }) => Promise<void>;
  onRemoveAdmin: (uid: string) => Promise<void>;
}

const NAV_ITEMS: { id: AdminTab; label: string; icon: React.ComponentType<{ className?: string }> }[] = [
  { id: 'overview', label: 'Ringkasan', icon: LayoutDashboard },
  { id: 'registrations', label: 'Pendaftaran', icon: Users },
  { id: 'catalog', label: 'Katalog & Batch', icon: BookOpen },
  { id: 'certificates', label: 'Sertifikat BNSP', icon: Award },
  { id: 'inbox', label: 'Pesan & Akses', icon: Inbox },
];

const REG_STATUS_LABELS: Record<RegistrationStatus, string> = {
  pending: 'Menunggu',
  confirmed: 'Dikonfirmasi',
  paid: 'Lunas',
  cancelled: 'Dibatalkan',
};

export const AdminPanel: React.FC<AdminPanelProps> = ({
  mode,
  theme,
  onToggleTheme,
  adminEmail,
  programs,
  programsSynced,
  registrations,
  certificates,
  inquiries,
  admins,
  onExitAdmin,
  onLogout,
  onOpenPublicVerify,
  onUpdateRegistration,
  onSaveProgram,
  onDeleteProgram,
  onSeedPrograms,
  onIssueCertificate,
  onToggleCertificateStatus,
  onUpdateInquiryStatus,
  onAddAdmin,
  onRemoveAdmin,
}) => {
  const [activeTab, setActiveTab] = useState<AdminTab>('overview');
  const [toast, setToast] = useState<string>('');

  // Registrations tab state
  const [regFilter, setRegFilter] = useState<'all' | RegistrationStatus>('all');
  const [regSearch, setRegSearch] = useState('');
  const [editingNoteMap, setEditingNoteMap] = useState<Record<string, string>>({});

  // Catalog tab state
  const [showNewProgramForm, setShowNewProgramForm] = useState(false);
  const [editingProgramId, setEditingProgramId] = useState<string | null>(null);
  const [confirmDeleteId, setConfirmDeleteId] = useState<string | null>(null);
  const [progForm, setProgForm] = useState({
    id: '',
    regCode: 'CL',
    title: '',
    scheme: 'bnsp' as ProgramScheme,
    cat: 'data' as ProgramCategory,
    feeUji: 400000,
    feeLatih: 150000,
    jp: 16,
    unitGroup: 'J.620600',
    batchLabel: '12-13 Feb 2027',
    batchPlace: 'Lab TUK Bantargebang',
    batchSeats: 15,
    outcome: '',
  });
  const [seeding, setSeeding] = useState(false);

  // Certificates tab state (using local date so WIB dates don't drift to yesterday/tomorrow UTC)
  const todayIso = formatLocalIsoDate();
  const [autoCertId, setAutoCertId] = useState(true);
  const [certForm, setCertForm] = useState(() => ({
    certId: computeNextCertificateId(certificates, 'BI', todayIso),
    holder: '',
    scheme: 'Business Intelligence Analyst',
    unitGroup: 'J.620100',
    issued: todayIso,
    assessor: ASSESSOR_TEAM[0].name,
    regBnsp: 'MET.000.004921 2022',
  }));
  const [customAssessors, setCustomAssessors] = useState<string[]>(() => {
    try {
      const raw = localStorage.getItem(CUSTOM_ASSESSORS_STORAGE_KEY);
      const parsed = raw ? JSON.parse(raw) : [];
      return Array.isArray(parsed) ? parsed.filter((x): x is string => typeof x === 'string') : [];
    } catch {
      return [];
    }
  });
  const [isAddingCustomAssessor, setIsAddingCustomAssessor] = useState(false);
  const [customAssessorDraft, setCustomAssessorDraft] = useState('');
  const [certError, setCertError] = useState('');
  const [issuingCert, setIssuingCert] = useState(false);
  const [exportingPdfId, setExportingPdfId] = useState<string | null>(null);

  const assessorOptions = useMemo(
    () =>
      mergeAssessorOptions(
        ASSESSOR_TEAM.map((a) => a.name),
        customAssessors,
        certificates
      ),
    [customAssessors, certificates]
  );

  // Keep auto-generated ID strictly synced with scheme code, issue year, and issued certificates
  useEffect(() => {
    if (!autoCertId) return;
    const code = inferSchemeRegCode(certForm.scheme, programs);
    const nextId = computeNextCertificateId(certificates, code, certForm.issued);
    setCertForm((prev) => (prev.certId === nextId ? prev : { ...prev, certId: nextId }));
  }, [autoCertId, certForm.scheme, certForm.issued, certificates, programs]);

  const saveCustomAssessorToList = (rawName: string): string | null => {
    const clean = rawName.trim();
    if (clean.length < 3) {
      setCertError('Nama asesor penguji minimal 3 karakter.');
      return null;
    }
    setCertError('');
    setCustomAssessors((prev) => {
      const exists = prev.some((n) => n.toLowerCase() === clean.toLowerCase());
      const next = exists ? prev : [...prev, clean];
      try {
        localStorage.setItem(CUSTOM_ASSESSORS_STORAGE_KEY, JSON.stringify(next));
      } catch {
        // ignore storage quota errors
      }
      return next;
    });
    setCertForm((prev) => ({ ...prev, assessor: clean }));
    setCustomAssessorDraft('');
    setIsAddingCustomAssessor(false);
    return clean;
  };

  // Admin allowlist form state
  const [newAdminForm, setNewAdminForm] = useState({ uid: '', email: '', label: '' });

  const showToast = (msg: string) => {
    setToast(msg);
    window.setTimeout(() => setToast((cur) => (cur === msg ? '' : cur)), 3200);
  };

  // Computed program total price (keeps feeUji + feeLatih mathematically consistent with price)
  const computedProgTotal =
    progForm.scheme === 'bnsp'
      ? Math.max(0, Number(progForm.feeUji) || 0) + Math.max(0, Number(progForm.feeLatih) || 0)
      : Math.max(0, Number(progForm.feeLatih) || 0);

  // KPI computations
  const pendingRegCount = useMemo(
    () => registrations.filter((r) => r.status === 'pending').length,
    [registrations]
  );
  const activeCertCount = useMemo(
    () => certificates.filter((c) => c.status === 'active').length,
    [certificates]
  );
  const newInquiryCount = useMemo(
    () => inquiries.filter((i) => i.status === 'new').length,
    [inquiries]
  );

  const filteredRegistrations = useMemo(() => {
    const q = regSearch.trim().toLowerCase();
    return registrations.filter((r) => {
      if (regFilter !== 'all' && r.status !== regFilter) return false;
      if (!q) return true;
      return [r.regCode, r.name, r.email, r.programTitle, r.batchLabel]
        .join(' ')
        .toLowerCase()
        .includes(q);
    });
  }, [registrations, regFilter, regSearch]);

  const handleExportCsv = () => {
    const csv = toRegistrationsCsv(filteredRegistrations);
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = `pendaftaran-tuk-2121-067-${todayIso}.csv`;
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    URL.revokeObjectURL(url);
    showToast('Berkas CSV pendaftaran berhasil diunduh.');
  };

  const prefillCertFromRegistration = (reg: Registration) => {
    const prog = programs.find((p) => p.id === reg.programId);
    const regCode = prog?.regCode || inferSchemeRegCode(reg.programTitle, programs);
    setAutoCertId(true);
    setIsAddingCustomAssessor(false);
    setCustomAssessorDraft('');
    setCertForm((prev) => ({
      certId: computeNextCertificateId(certificates, regCode, todayIso),
      holder: reg.name,
      scheme: reg.programTitle,
      unitGroup: prog?.unitGroup || 'J.620100',
      issued: todayIso,
      assessor: prev.assessor || ASSESSOR_TEAM[0].name,
      regBnsp: prev.regBnsp || 'MET.000.004921 2022',
    }));
    setActiveTab('certificates');
    showToast(`Formulir sertifikat siap diterbitkan untuk ${reg.name}.`);
  };

  const liveDigestPreview = useMemo(() => {
    if (!certForm.certId.trim() || !certForm.holder.trim()) return '';
    return certDigest(certForm.certId, {
      // holder sengaja tidak ikut: cap tidak boleh membocorkan nama.
      scheme: certForm.scheme.trim(),
      unitGroup: certForm.unitGroup.trim(),
      issued: certForm.issued.trim(),
      regBnsp: certForm.regBnsp.trim(),
    });
  }, [certForm]);

  const handleIssueCertSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setCertError('');
    const normalizedId = certForm.certId.trim().toUpperCase();
    if (!isValidCertificateId(normalizedId)) {
      setCertError('Format ID harus DMI-BNSP-TAHUN-KODE-NOMOR (contoh: DMI-BNSP-2026-JW-0001).');
      return;
    }
    if (certificates.some((c) => c.certId.trim().toUpperCase() === normalizedId)) {
      setCertError(`ID sertifikat ${normalizedId} sudah terdaftar. Klik tombol Auto untuk nomor urut berikutnya.`);
      return;
    }
    if (certForm.holder.trim().length < 3) {
      setCertError('Nama pemegang sertifikat minimal 3 karakter.');
      return;
    }

    let finalAssessor = certForm.assessor.trim();
    if (isAddingCustomAssessor) {
      const saved = saveCustomAssessorToList(customAssessorDraft);
      if (!saved) return;
      finalAssessor = saved;
    }
    if (finalAssessor.length < 3) {
      setCertError('Pilih atau tambahkan nama asesor penguji minimal 3 karakter.');
      return;
    }

    setIssuingCert(true);
    try {
      const payload = { ...certForm, certId: normalizedId, assessor: finalAssessor };
      const issued = await onIssueCertificate(payload);
      showToast(`Sertifikat ${issued.certId} berhasil diterbitkan dengan SHA-256 aktif.`);
      setAutoCertId(true);
      const nextCode = inferSchemeRegCode(payload.scheme, programs);
      const nextId = computeNextCertificateId(
        [...certificates, { certId: issued.certId }],
        nextCode,
        payload.issued
      );
      setCertForm((prev) => ({
        ...prev,
        certId: nextId,
        assessor: finalAssessor,
        holder: '',
      }));
    } catch {
      setCertError('Gagal menerbitkan sertifikat. Periksa format kolom atau izin akun.');
    } finally {
      setIssuingCert(false);
    }
  };

  const handleExportCertPdf = async (cert: Certificate) => {
    setExportingPdfId(cert.certId);
    try {
      const { filename } = await exportCertificatePdf(cert);
      showToast(`Sertifikat PDF (${filename}) berhasil diekspor.`);
    } catch {
      showToast('Gagal mengekspor sertifikat PDF. Silakan coba lagi.');
    } finally {
      setExportingPdfId(null);
    }
  };

  const startEditProgram = (p: Program) => {
    setEditingProgramId(p.id);
    setConfirmDeleteId(null);
    setShowNewProgramForm(true);
    const firstBatch = p.batches[0] || {
      label: '12-13 Feb 2027',
      mode: 'Teori online + uji tatap muka',
      place: 'Lab TUK Bantargebang',
      seats: 15,
    };
    setProgForm({
      id: p.id,
      regCode: p.regCode,
      title: p.title,
      scheme: p.scheme,
      cat: p.cat,
      feeUji: p.scheme === 'bnsp' ? p.feeUji : 0,
      feeLatih: p.feeLatih,
      jp: p.jp,
      unitGroup: p.unitGroup,
      batchLabel: firstBatch.label,
      batchPlace: firstBatch.place,
      batchSeats: firstBatch.seats,
      outcome: p.outcome,
    });
  };

  const handleProgramSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    const existing = editingProgramId
      ? programs.find((p) => p.id === editingProgramId)
      : undefined;
    const catLabelMap: Record<ProgramCategory, string> = {
      data: 'Data & BI',
      rpl: 'Rekayasa Perangkat Lunak',
      bisnis: 'Manajemen & Bisnis',
    };
    const isBnsp = progForm.scheme === 'bnsp';
    const feeUjiClean = isBnsp ? Math.max(0, Number(progForm.feeUji) || 0) : 0;
    const feeLatihClean = Math.max(0, Number(progForm.feeLatih) || 0);
    const totalPrice = feeUjiClean + feeLatihClean;

    const cleanId =
      existing?.id ||
      progForm.title
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/(^-|-$)/g, '')
        .slice(0, 48) ||
      `prog-${Date.now()}`;

    const nextProgram: Program = {
      id: cleanId,
      regCode: progForm.regCode.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 4) || 'DM',
      title: progForm.title.trim(),
      scheme: progForm.scheme,
      schemeLabel: isBnsp ? 'Sertifikasi BNSP (SKKNI)' : 'Pelatihan Mandiri / Workshop',
      schemeCode:
        existing?.schemeCode ||
        (isBnsp
          ? `SKKNI TIK - Skema Okupasi ${progForm.title.trim()}`
          : 'Pelatihan teknis, sertifikat penyelesaian PT Dharma Masagi Indonesia'),
      cat: progForm.cat,
      catLabel: catLabelMap[progForm.cat],
      price: totalPrice,
      feeUji: feeUjiClean,
      feeLatih: feeLatihClean,
      jp: Math.max(1, Number(progForm.jp) || 8),
      unitGroup: isBnsp ? progForm.unitGroup.trim() || 'J.620000' : '',
      audience:
        existing?.audience ||
        'Profesional, mahasiswa tingkat akhir, dan tenaga vokasi yang membutuhkan pengakuan kompetensi resmi.',
      outcome:
        progForm.outcome.trim() ||
        'Peserta mampu menguasai standar kerja industri dan lulus asesmen kompetensi secara objektif.',
      delivery:
        existing?.delivery ||
        (isBnsp
          ? 'Teori online + praktik uji kompetensi tatap muka di laboratorium TUK Bekasi.'
          : 'Workshop online live dengan pendampingan tugas.'),
      req: existing?.req || ['Laptop dengan koneksi internet stabil'],
      units: existing?.units || [],
      curriculum: existing?.curriculum || [
        { day: 'Sesi 1 - Fondasi & Praktik', items: ['Pengenalan standar kompetensi dan studi kasus'] },
      ],
      batches: existing && existing.batches.length > 0
        ? [
            {
              ...existing.batches[0],
              label: progForm.batchLabel.trim(),
              place: progForm.batchPlace.trim(),
              seats: Math.max(0, Number(progForm.batchSeats)),
            },
            ...existing.batches.slice(1),
          ]
        : [
            {
              label: progForm.batchLabel.trim(),
              mode: isBnsp ? 'Teori online + uji tatap muka' : 'Workshop online live',
              place: progForm.batchPlace.trim(),
              seats: Math.max(1, Number(progForm.batchSeats)),
            },
          ],
      active: existing ? existing.active : true,
    };

    await onSaveProgram(nextProgram, !existing);
    setShowNewProgramForm(false);
    setEditingProgramId(null);
    showToast(existing ? `Program "${nextProgram.title}" diperbarui.` : `Program "${nextProgram.title}" ditambahkan.`);
  };

  const activeNavTitle = NAV_ITEMS.find((n) => n.id === activeTab)?.label || 'Ringkasan';

  return (
    <div
      data-testid="admin-panel-root"
      className="min-h-screen bg-[#F5F0E6] dark:bg-[#0A1628] text-[#0E1F38] dark:text-[#F4EFE6] flex flex-col lg:flex-row transition-colors"
    >
      {/* Fixed 260px Sidebar on Desktop */}
      <aside className="w-full lg:w-[260px] lg:min-h-screen bg-[#FDFBF7] dark:bg-[#11223D] border-b lg:border-b-0 lg:border-r border-[#DFD5C3] dark:border-[#1F365B] flex flex-col shrink-0">
        <div className="h-16 px-5 border-b border-[#DFD5C3] dark:border-[#1F365B] flex items-center justify-between gap-2">
          <div className="flex items-center gap-2.5 min-w-0">
            <img
              src={DMI_BRAND_MARK}
              alt="Dharma Masagi"
              className="h-7 w-auto object-contain rounded-md dark:bg-[#F4EFE6]/92 dark:px-1.5 dark:py-0.5 dark:ring-1 dark:ring-white/25"
            />
            <div className="min-w-0">
              <div className="text-sm font-bold text-[#0E1F38] dark:text-[#F4EFE6] truncate">
                Admin TUK
              </div>
              <div className="font-mono text-[10px] text-[#637083] dark:text-[#8FA0B8] truncate">
                {INSTITUTION_INFO.tukCode}
              </div>
            </div>
          </div>
          <button
            type="button"
            onClick={onExitAdmin}
            className="lg:hidden inline-flex items-center gap-1 text-xs font-medium text-[#B84310] dark:text-[#F5935A]"
          >
            <ArrowLeft className="w-3.5 h-3.5" />
            Situs
          </button>
        </div>

        <nav aria-label="Navigasi Panel Admin" className="p-3 flex lg:flex-col gap-1 overflow-x-auto">
          {NAV_ITEMS.map((item) => {
            const Icon = item.icon;
            const active = activeTab === item.id;
            return (
              <button
                key={item.id}
                type="button"
                onClick={() => setActiveTab(item.id)}
                data-testid={`admin-tab-${item.id}`}
                className={`flex items-center justify-between gap-2.5 px-3 py-2.5 rounded-lg text-[13px] font-medium whitespace-nowrap transition-colors cursor-pointer ${
                  active
                    ? 'bg-[#0E1F38] dark:bg-[#EDE4D3] text-[#FDFBF7] dark:text-[#0A1628]'
                    : 'text-[#3E4F69] dark:text-[#C7BFAF] hover:bg-[#EAE2D3] dark:hover:bg-[#172C4D] hover:text-[#0E1F38] dark:hover:text-[#F4EFE6]'
                }`}
              >
                <span className="flex items-center gap-2.5">
                  <Icon className="w-4 h-4 shrink-0" />
                  <span>{item.label}</span>
                </span>
                {item.id === 'registrations' && pendingRegCount > 0 && (
                  <span
                    className={`font-mono text-[11px] tabular-nums ${
                      active ? 'opacity-90 font-semibold' : 'text-[#B84310] dark:text-[#F5935A] font-semibold'
                    }`}
                  >
                    {pendingRegCount}
                  </span>
                )}
                {item.id === 'inbox' && newInquiryCount > 0 && (
                  <span
                    className={`font-mono text-[11px] tabular-nums ${
                      active ? 'opacity-90 font-semibold' : 'text-[#B84310] dark:text-[#F5935A] font-semibold'
                    }`}
                  >
                    {newInquiryCount}
                  </span>
                )}
              </button>
            );
          })}
        </nav>

        <div className="hidden lg:flex flex-col gap-2 mt-auto p-4 border-t border-[#DFD5C3] dark:border-[#1F365B]">
          <div className="text-xs text-[#3E4F69] dark:text-[#C7BFAF] truncate" title={adminEmail}>
            {adminEmail}
          </div>
          <div className="font-mono text-[10.5px] uppercase tracking-wider font-semibold text-[#B84310] dark:text-[#F5935A]">
            {mode === 'live' ? 'Database Live' : 'Mode Sandbox Lokal'}
          </div>
          <div className="flex gap-2 pt-2">
            <button
              type="button"
              onClick={onExitAdmin}
              data-testid="admin-exit-btn"
              className="flex-1 h-9 px-2.5 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] text-xs font-medium text-[#0E1F38] dark:text-[#EDE4D3] hover:bg-[#EAE2D3] dark:hover:bg-[#172C4D] inline-flex items-center justify-center gap-1.5 transition-colors cursor-pointer"
            >
              <ArrowLeft className="w-3.5 h-3.5" />
              Situs Publik
            </button>
            <button
              type="button"
              onClick={() => void onLogout()}
              data-testid="admin-logout-btn"
              aria-label="Keluar dari akun"
              title="Keluar"
              className="h-9 px-2.5 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] text-xs text-[#637083] dark:text-[#8FA0B8] hover:text-red-600 dark:hover:text-red-400 hover:bg-[#EAE2D3] dark:hover:bg-[#172C4D] inline-flex items-center justify-center transition-colors cursor-pointer"
            >
              <LogOut className="w-3.5 h-3.5" />
            </button>
          </div>
        </div>
      </aside>

      {/* Main Workspace */}
      <div className="flex-1 min-w-0 flex flex-col">
        {/* Top Breadcrumb Bar */}
        <header className="h-16 px-5 lg:px-8 bg-[#FDFBF7]/78 dark:bg-[#11223D]/75 backdrop-blur-xl backdrop-saturate-150 border-b border-[#DFD5C3]/80 dark:border-[#243D66]/75 shadow-[0_1px_12px_rgba(14,31,56,0.05)] dark:shadow-[0_4px_18px_rgba(0,0,0,0.28)] flex items-center justify-between gap-4 sticky top-0 z-20 transition-colors">
          <div className="flex items-center gap-2 text-sm">
            <span className="text-[#637083] dark:text-[#8FA0B8]">Panel Admin</span>
            <span className="text-[#C9BDA7] dark:text-[#2C4770]">/</span>
            <h1 className="font-semibold text-[#0E1F38] dark:text-[#F4EFE6]">{activeNavTitle}</h1>
          </div>

          <div className="flex items-center gap-2.5">
            {mode === 'sandbox' && (
              <span className="text-xs font-mono text-[#B84310] dark:text-[#F5935A] font-medium hidden sm:inline">
                Sesi Uji Lokal (Sandbox)
              </span>
            )}
            <button
              type="button"
              onClick={onToggleTheme}
              data-testid="admin-theme-toggle"
              aria-label={theme === 'dark' ? 'Beralih ke mode terang' : 'Beralih ke mode gelap'}
              title={theme === 'dark' ? 'Mode Terang' : 'Mode Gelap'}
              className="w-9 h-9 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] text-[#3E4F69] dark:text-[#EDE4D3] hover:bg-[#EAE2D3] dark:hover:bg-[#172C4D] inline-flex items-center justify-center transition-colors cursor-pointer"
            >
              {theme === 'dark' ? (
                <Sun className="w-4 h-4 text-[#EDE4D3]" />
              ) : (
                <Moon className="w-4 h-4 text-[#0E1F38]" />
              )}
            </button>
            <button
              type="button"
              onClick={onExitAdmin}
              className="hidden sm:inline-flex items-center gap-1.5 h-9 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] text-xs font-medium text-[#0E1F38] dark:text-[#EDE4D3] hover:bg-[#EAE2D3] dark:hover:bg-[#172C4D] transition-colors cursor-pointer"
            >
              <ArrowLeft className="w-3.5 h-3.5" />
              Kembali ke Situs
            </button>
          </div>
        </header>

        {toast && (
          <div
            role="status"
            className="mx-5 lg:mx-8 mt-4 px-4 py-2.5 rounded-lg bg-emerald-50 dark:bg-emerald-950/50 border border-emerald-200 dark:border-emerald-800 text-xs font-medium text-emerald-800 dark:text-emerald-300 flex items-center gap-2"
          >
            <Check className="w-4 h-4 shrink-0" />
            <span>{toast}</span>
          </div>
        )}

        <main className="flex-1 p-5 lg:p-8 max-w-[1280px] w-full space-y-6">
          {/* TAB 1: OVERVIEW */}
          {activeTab === 'overview' && (
            <>
              <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
                {[
                  { label: 'Total Pendaftaran', value: registrations.length, sub: 'Semua skema & batch' },
                  { label: 'Menunggu Verifikasi', value: pendingRegCount, sub: 'Perlu konfirmasi admisi' },
                  { label: 'Sertifikat BNSP Aktif', value: activeCertCount, sub: 'Terverifikasi SHA-256' },
                  { label: 'Pesan Masuk Baru', value: newInquiryCount, sub: 'Formulir kontak publik' },
                ].map((kpi, idx) => (
                  <div
                    key={kpi.label}
                    className={`bg-[#FDFBF7] dark:bg-[#11223D] border rounded-xl p-5 shadow-[0_1px_2px_rgba(14,31,56,0.04)] ${
                      idx === 1 && pendingRegCount > 0
                        ? 'border-[#ECC3A8] dark:border-[#F27435]/45'
                        : 'border-[#DFD5C3] dark:border-[#1F365B]'
                    }`}
                  >
                    <div className="text-xs font-medium text-[#637083] dark:text-[#8FA0B8] mb-2">
                      {kpi.label}
                    </div>
                    <div
                      className={`text-3xl font-bold tracking-tight tabular-nums ${
                        idx === 1 && pendingRegCount > 0
                          ? 'text-[#B84310] dark:text-[#F5935A]'
                          : 'text-[#0E1F38] dark:text-[#F4EFE6]'
                      }`}
                    >
                      {kpi.value}
                    </div>
                    <div className="text-xs text-[#637083] dark:text-[#8FA0B8] mt-1">{kpi.sub}</div>
                  </div>
                ))}
              </div>

              <div className="grid grid-cols-1 xl:grid-cols-3 gap-5">
                <div className="xl:col-span-2 bg-[#FDFBF7] dark:bg-[#11223D] border border-[#DFD5C3] dark:border-[#1F365B] rounded-xl overflow-hidden shadow-[0_1px_2px_rgba(14,31,56,0.04)]">
                  <div className="px-5 py-4 border-b border-[#DFD5C3] dark:border-[#1F365B] flex items-center justify-between">
                    <h2 className="text-sm font-semibold text-[#0E1F38] dark:text-[#F4EFE6]">
                      Pendaftaran Terbaru
                    </h2>
                    <button
                      type="button"
                      onClick={() => setActiveTab('registrations')}
                      className="text-xs font-semibold text-[#B84310] dark:text-[#F5935A] hover:underline cursor-pointer"
                    >
                      Kelola semua
                    </button>
                  </div>
                  <div className="overflow-x-auto">
                    <table className="w-full text-left text-xs">
                      <thead className="bg-[#EAE2D3] dark:bg-[#172C4D] text-[#3E4F69] dark:text-[#C7BFAF] border-b border-[#DFD5C3] dark:border-[#1F365B]">
                        <tr>
                          <th className="px-4 py-3 font-semibold">No. Registrasi</th>
                          <th className="px-4 py-3 font-semibold">Peserta</th>
                          <th className="px-4 py-3 font-semibold">Program</th>
                          <th className="px-4 py-3 font-semibold">Status</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-[#DFD5C3] dark:divide-[#1F365B]">
                        {registrations.slice(0, 5).map((r) => (
                          <tr key={r.regCode} className="hover:bg-[#F5F0E6]/60 dark:hover:bg-[#172C4D]/50">
                            <td className="px-4 py-3 font-mono text-[11px] font-semibold text-[#B84310] dark:text-[#F5935A]">
                              {r.regCode}
                            </td>
                            <td className="px-4 py-3">
                              <div className="font-medium text-[#0E1F38] dark:text-[#F4EFE6]">{r.name}</div>
                              <div className="text-[11px] text-[#637083] dark:text-[#8FA0B8]">{r.affiliation}</div>
                            </td>
                            <td className="px-4 py-3 text-[#3E4F69] dark:text-[#C7BFAF]">
                              {r.programTitle}
                            </td>
                            <td className="px-4 py-3 font-semibold text-[#0E1F38] dark:text-[#F4EFE6]">
                              {REG_STATUS_LABELS[r.status]}
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                </div>

                <div className="bg-[#FDFBF7] dark:bg-[#11223D] border border-[#DFD5C3] dark:border-[#1F365B] rounded-xl p-5 space-y-4 shadow-[0_1px_2px_rgba(14,31,56,0.04)]">
                  <h2 className="text-sm font-semibold text-[#0E1F38] dark:text-[#F4EFE6]">
                    Aksi Cepat Admisi
                  </h2>
                  <div className="space-y-2.5">
                    <button
                      type="button"
                      onClick={() => setActiveTab('certificates')}
                      className="w-full h-10 px-3.5 rounded-lg bg-[#E05A1E] dark:bg-[#F27435] text-white dark:text-[#0A1628] text-xs font-semibold flex items-center justify-center gap-2 hover:bg-[#C94B14] dark:hover:bg-[#FF8A4F] transition-colors cursor-pointer"
                    >
                      <Award className="w-4 h-4" />
                      Terbitkan Sertifikat BNSP Baru
                    </button>
                    <button
                      type="button"
                      onClick={() => {
                        setActiveTab('catalog');
                        setEditingProgramId(null);
                        setShowNewProgramForm(true);
                      }}
                      className="w-full h-10 px-3.5 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] text-xs font-semibold text-[#0E1F38] dark:text-[#F4EFE6] flex items-center justify-center gap-2 hover:bg-[#EAE2D3] dark:hover:bg-[#172C4D] transition-colors cursor-pointer"
                    >
                      <Plus className="w-4 h-4" />
                      Tambah Program / Skema
                    </button>
                    <button
                      type="button"
                      onClick={handleExportCsv}
                      className="w-full h-10 px-3.5 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] text-xs font-semibold text-[#0E1F38] dark:text-[#F4EFE6] flex items-center justify-center gap-2 hover:bg-[#EAE2D3] dark:hover:bg-[#172C4D] transition-colors cursor-pointer"
                    >
                      <Download className="w-4 h-4" />
                      Ekspor CSV Pendaftaran
                    </button>
                  </div>

                  <div className="pt-3 border-t border-[#DFD5C3] dark:border-[#1F365B] text-xs text-[#3E4F69] dark:text-[#C7BFAF] space-y-1">
                    <div className="flex items-center gap-1.5 font-semibold text-[#0E1F38] dark:text-[#F4EFE6]">
                      <Database className="w-3.5 h-3.5 text-[#B84310] dark:text-[#F5935A]" />
                      Siap Deploy 1GB VPS &amp; MySQL
                    </div>
                    <p className="leading-relaxed">
                      Skema tabel MySQL 8 / MariaDB siap pakai tersedia di proyek (<code className="font-mono text-[#0E1F38] dark:text-[#EDE4D3]">database/mysql-schema.sql</code>) dengan frontend statis ringan tanpa beban runtime berat.
                    </p>
                  </div>
                </div>
              </div>
            </>
          )}

          {/* TAB 2: REGISTRATIONS */}
          {activeTab === 'registrations' && (
            <div className="space-y-4">
              <div className="flex flex-col md:flex-row md:items-center justify-between gap-3">
                <div className="flex flex-wrap items-center gap-2">
                  <div className="relative">
                    <Search className="w-4 h-4 text-[#637083] dark:text-[#8FA0B8] absolute left-3 top-1/2 -translate-y-1/2" />
                    <input
                      type="search"
                      value={regSearch}
                      onChange={(e) => setRegSearch(e.target.value)}
                      placeholder="Cari nomor reg, nama, email..."
                      className="h-10 pl-9 pr-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-[#FDFBF7] dark:bg-[#11223D] text-xs text-[#0E1F38] dark:text-[#F4EFE6] placeholder:text-[#637083] dark:placeholder:text-[#8FA0B8] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435] w-64"
                    />
                  </div>
                  {(['all', 'pending', 'confirmed', 'paid', 'cancelled'] as const).map((st) => (
                    <button
                      key={st}
                      type="button"
                      onClick={() => setRegFilter(st)}
                      className={`h-9 px-3 rounded-lg border text-xs font-medium transition-colors cursor-pointer ${
                        regFilter === st
                          ? 'bg-[#0E1F38] dark:bg-[#EDE4D3] text-[#FDFBF7] dark:text-[#0A1628] border-transparent'
                          : 'bg-[#FDFBF7] dark:bg-[#11223D] border-[#DFD5C3] dark:border-[#1F365B] text-[#3E4F69] dark:text-[#C7BFAF] hover:bg-[#EAE2D3] dark:hover:bg-[#172C4D]'
                      }`}
                    >
                      {st === 'all' ? 'Semua' : REG_STATUS_LABELS[st]}
                    </button>
                  ))}
                </div>

                <button
                  type="button"
                  onClick={handleExportCsv}
                  className="inline-flex items-center gap-1.5 h-10 px-3.5 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-[#FDFBF7] dark:bg-[#11223D] text-xs font-semibold text-[#0E1F38] dark:text-[#F4EFE6] hover:bg-[#EAE2D3] dark:hover:bg-[#172C4D] transition-colors cursor-pointer shrink-0"
                >
                  <Download className="w-3.5 h-3.5" />
                  Ekspor CSV ({filteredRegistrations.length})
                </button>
              </div>

              <div className="bg-[#FDFBF7] dark:bg-[#11223D] border border-[#DFD5C3] dark:border-[#1F365B] rounded-xl overflow-hidden shadow-[0_1px_2px_rgba(14,31,56,0.04)]">
                <div className="overflow-x-auto">
                  <table className="w-full text-left text-xs">
                    <thead className="bg-[#EAE2D3] dark:bg-[#172C4D] text-[#3E4F69] dark:text-[#C7BFAF] border-b border-[#DFD5C3] dark:border-[#1F365B]">
                      <tr>
                        <th className="px-4 py-3 font-semibold">Registrasi &amp; Peserta</th>
                        <th className="px-4 py-3 font-semibold">Program &amp; Batch</th>
                        <th className="px-4 py-3 font-semibold">Biaya</th>
                        <th className="px-4 py-3 font-semibold">Status &amp; Catatan Admisi</th>
                        <th className="px-4 py-3 font-semibold text-right">Aksi</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-[#DFD5C3] dark:divide-[#1F365B]">
                      {filteredRegistrations.map((r) => {
                        const noteVal =
                          editingNoteMap[r.regCode] !== undefined
                            ? editingNoteMap[r.regCode]
                            : r.adminNote;
                        return (
                          <tr key={r.regCode} data-testid={`admin-reg-row-${r.regCode}`} className="hover:bg-[#F5F0E6]/50 dark:hover:bg-[#172C4D]/40">
                            <td className="px-4 py-3.5 align-top">
                              <div className="font-mono font-semibold text-[#B84310] dark:text-[#F5935A]">
                                {r.regCode}
                              </div>
                              <div className="font-semibold text-[#0E1F38] dark:text-[#F4EFE6] mt-0.5">
                                {r.name}
                              </div>
                              <div className="text-[#637083] dark:text-[#8FA0B8]">
                                {r.email} &middot; {r.phone}
                              </div>
                            </td>
                            <td className="px-4 py-3.5 align-top">
                              <div className="font-medium text-[#0E1F38] dark:text-[#F4EFE6]">
                                {r.programTitle}
                              </div>
                              <div className="text-[#3E4F69] dark:text-[#C7BFAF]">
                                {r.batchLabel} &middot; {r.batchPlace}
                              </div>
                              <div className="text-[11px] text-[#637083] dark:text-[#8FA0B8]">{r.affiliation}</div>
                            </td>
                            <td className="px-4 py-3.5 align-top font-semibold tabular-nums text-[#0E1F38] dark:text-[#F4EFE6]">
                              {formatRupiah(r.totalPrice)}
                            </td>
                            <td className="px-4 py-3.5 align-top space-y-2 min-w-[230px]">
                              <select
                                aria-label={`Status untuk ${r.name}`}
                                value={r.status}
                                onChange={(e) => {
                                  const next = e.target.value as RegistrationStatus;
                                  void onUpdateRegistration(r.regCode, next, noteVal).then(() =>
                                    showToast(`Status ${r.regCode} diubah ke ${REG_STATUS_LABELS[next]}.`)
                                  );
                                }}
                                data-testid={`status-select-${r.regCode}`}
                                className="w-full h-9 px-2.5 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-[#FDFBF7] dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] text-xs font-medium focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                              >
                                <option value="pending">Menunggu Konfirmasi</option>
                                <option value="confirmed">Kursi Dikonfirmasi</option>
                                <option value="paid">Lunas / Terjadwal</option>
                                <option value="cancelled">Dibatalkan</option>
                              </select>
                              <div className="flex gap-1.5">
                                <input
                                  type="text"
                                  value={noteVal}
                                  onChange={(e) =>
                                    setEditingNoteMap((prev) => ({
                                      ...prev,
                                      [r.regCode]: e.target.value,
                                    }))
                                  }
                                  placeholder="Catatan admisi..."
                                  className="flex-1 h-8 px-2.5 rounded border border-[#DFD5C3] dark:border-[#2C4770] bg-[#EAE2D3]/60 dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] text-[11.5px] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                                />
                                <button
                                  type="button"
                                  onClick={() =>
                                    void onUpdateRegistration(r.regCode, r.status, noteVal).then(() =>
                                      showToast(`Catatan ${r.regCode} disimpan.`)
                                    )
                                  }
                                  className="h-8 px-2.5 rounded border border-[#C9BDA7] dark:border-[#2C4770] text-[11px] font-medium text-[#0E1F38] dark:text-[#EDE4D3] hover:bg-[#EAE2D3] dark:hover:bg-[#172C4D] transition-colors cursor-pointer"
                                >
                                  Simpan
                                </button>
                              </div>
                            </td>
                            <td className="px-4 py-3.5 align-top text-right">
                              {r.scheme === 'bnsp' && (
                                <button
                                  type="button"
                                  onClick={() => prefillCertFromRegistration(r)}
                                  className="inline-flex items-center gap-1 h-8 px-2.5 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] text-[#0E1F38] dark:text-[#EDE4D3] text-[11px] font-semibold hover:border-[#0E1F38] hover:bg-[#EAE2D3]/70 dark:hover:border-[#EDE4D3] dark:hover:bg-[#172C4D] transition-colors cursor-pointer"
                                >
                                  <FileCheck2 className="w-3.5 h-3.5 text-[#B84310] dark:text-[#F5935A]" />
                                  Terbitkan Sertifikat
                                </button>
                              )}
                            </td>
                          </tr>
                        );
                      })}
                      {filteredRegistrations.length === 0 && (
                        <tr>
                          <td colSpan={5} className="px-4 py-10 text-center text-[#637083] dark:text-[#8FA0B8]">
                            Belum ada data pendaftaran yang sesuai filter.
                          </td>
                        </tr>
                      )}
                    </tbody>
                  </table>
                </div>
              </div>
            </div>
          )}

          {/* TAB 3: CATALOG & BATCHES */}
          {activeTab === 'catalog' && (
            <div className="space-y-4">
              <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                  <h2 className="text-base font-bold text-[#0E1F38] dark:text-[#F4EFE6]">
                    Manajemen Skema, Biaya &amp; Kuota Batch
                  </h2>
                  <p className="text-xs text-[#637083] dark:text-[#8FA0B8]">
                    Perubahan harga, jadwal batch, atau status aktif langsung tampil pada katalog publik.
                  </p>
                </div>
                <div className="flex items-center gap-2">
                  {mode === 'live' && !programsSynced && (
                    <button
                      type="button"
                      disabled={seeding}
                      onClick={() => {
                        setSeeding(true);
                        void onSeedPrograms()
                          .then(() => showToast('6 program bawaan berhasil disinkronkan ke database.'))
                          .finally(() => setSeeding(false));
                      }}
                      className="h-10 px-3.5 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] text-[#0E1F38] dark:text-[#EDE4D3] text-xs font-semibold hover:bg-[#EAE2D3] dark:hover:bg-[#172C4D] transition-colors cursor-pointer"
                    >
                      {seeding ? 'Menyinkronkan...' : 'Sinkronkan 6 Program Bawaan'}
                    </button>
                  )}
                  <button
                    type="button"
                    onClick={() => {
                      setEditingProgramId(null);
                      setProgForm({
                        id: '',
                        regCode: 'CL',
                        title: '',
                        scheme: 'bnsp',
                        cat: 'rpl',
                        feeUji: 400000,
                        feeLatih: 150000,
                        jp: 16,
                        unitGroup: 'J.620600',
                        batchLabel: '14-15 Feb 2027',
                        batchPlace: 'Lab TUK Bantargebang',
                        batchSeats: 15,
                        outcome: '',
                      });
                      setShowNewProgramForm((v) => !v);
                    }}
                    className="inline-flex items-center gap-1.5 h-10 px-4 rounded-lg bg-[#E05A1E] dark:bg-[#F27435] text-white dark:text-[#0A1628] text-xs font-semibold hover:bg-[#C94B14] dark:hover:bg-[#FF8A4F] transition-colors cursor-pointer"
                  >
                    <Plus className="w-4 h-4" />
                    Tambah Program
                  </button>
                </div>
              </div>

              {showNewProgramForm && (
                <form
                  onSubmit={(e) => void handleProgramSubmit(e)}
                  className="bg-[#FDFBF7] dark:bg-[#11223D] border border-[#C9BDA7] dark:border-[#2C4770] rounded-xl p-5 space-y-4 shadow-sm"
                >
                  <div className="flex items-center justify-between">
                    <h3 className="text-sm font-bold text-[#0E1F38] dark:text-[#F4EFE6]">
                      {editingProgramId ? 'Ubah Program & Batch Terdekat' : 'Tambah Program Baru'}
                    </h3>
                    <button
                      type="button"
                      onClick={() => {
                        setShowNewProgramForm(false);
                        setEditingProgramId(null);
                      }}
                      className="text-xs text-[#637083] dark:text-[#8FA0B8] hover:text-[#0E1F38] dark:hover:text-[#F4EFE6] cursor-pointer"
                    >
                      Tutup
                    </button>
                  </div>

                  <div className="grid grid-cols-1 md:grid-cols-3 gap-3.5 text-xs">
                    <div className="md:col-span-2">
                      <label className="block font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1">Judul Program</label>
                      <input
                        required
                        minLength={3}
                        value={progForm.title}
                        onChange={(e) => setProgForm({ ...progForm, title: e.target.value })}
                        placeholder="Contoh: Junior Network Administrator"
                        className="w-full h-10 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                      />
                    </div>
                    <div>
                      <label className="block font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1">Kode Reg (2-4 huruf)</label>
                      <input
                        required
                        maxLength={4}
                        value={progForm.regCode}
                        onChange={(e) => setProgForm({ ...progForm, regCode: e.target.value.toUpperCase() })}
                        className="w-full h-10 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] font-mono uppercase focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                      />
                    </div>

                    <div>
                      <label className="block font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1">Skema</label>
                      <select
                        value={progForm.scheme}
                        onChange={(e) => {
                          const nextScheme = e.target.value as ProgramScheme;
                          setProgForm({
                            ...progForm,
                            scheme: nextScheme,
                            feeUji: nextScheme === 'bnsp' ? (progForm.feeUji || 400000) : 0,
                          });
                        }}
                        className="w-full h-10 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                      >
                        <option value="bnsp">Sertifikasi BNSP (SKKNI)</option>
                        <option value="mandiri">Pelatihan Mandiri</option>
                      </select>
                    </div>
                    <div>
                      <label className="block font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1">Kategori</label>
                      <select
                        value={progForm.cat}
                        onChange={(e) => setProgForm({ ...progForm, cat: e.target.value as ProgramCategory })}
                        className="w-full h-10 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                      >
                        <option value="data">Data &amp; BI</option>
                        <option value="rpl">Rekayasa Perangkat Lunak</option>
                        <option value="bisnis">Manajemen &amp; Bisnis</option>
                      </select>
                    </div>
                    <div>
                      <label className="block font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1">Durasi (JP)</label>
                      <input
                        type="number"
                        min={1}
                        required
                        value={progForm.jp}
                        onChange={(e) => setProgForm({ ...progForm, jp: Number(e.target.value) })}
                        className="w-full h-10 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] tabular-nums focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                      />
                    </div>

                    {progForm.scheme === 'bnsp' && (
                      <div>
                        <label className="block font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1">Biaya Uji BNSP (IDR)</label>
                        <input
                          type="number"
                          min={0}
                          required
                          value={progForm.feeUji}
                          onChange={(e) => setProgForm({ ...progForm, feeUji: Number(e.target.value) })}
                          className="w-full h-10 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] tabular-nums focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                        />
                      </div>
                    )}
                    <div>
                      <label className="block font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1">Biaya Pelatihan (IDR)</label>
                      <input
                        type="number"
                        min={0}
                        required
                        value={progForm.feeLatih}
                        onChange={(e) => setProgForm({ ...progForm, feeLatih: Number(e.target.value) })}
                        className="w-full h-10 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] tabular-nums focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                      />
                    </div>
                    {progForm.scheme === 'bnsp' ? (
                      <div>
                        <label className="block font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1">Grup Unit SKKNI</label>
                        <input
                          value={progForm.unitGroup}
                          onChange={(e) => setProgForm({ ...progForm, unitGroup: e.target.value })}
                          placeholder="J.620600"
                          className="w-full h-10 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] font-mono focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                        />
                      </div>
                    ) : (
                      <div className="flex flex-col justify-end">
                        <div className="h-10 px-3 rounded-lg bg-[#EAE2D3]/70 dark:bg-[#0C1A30] border border-[#DFD5C3] dark:border-[#1F365B] flex items-center justify-between text-[#3E4F69] dark:text-[#C7BFAF]">
                          <span>Total Biaya</span>
                          <strong className="text-[#0E1F38] dark:text-[#F4EFE6] tabular-nums">
                            {formatRupiah(computedProgTotal)}
                          </strong>
                        </div>
                      </div>
                    )}

                    <div>
                      <label className="block font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1">Jadwal Batch Terdekat</label>
                      <input
                        required
                        value={progForm.batchLabel}
                        onChange={(e) => setProgForm({ ...progForm, batchLabel: e.target.value })}
                        className="w-full h-10 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                      />
                    </div>
                    <div>
                      <label className="block font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1">Lokasi Batch</label>
                      <input
                        required
                        value={progForm.batchPlace}
                        onChange={(e) => setProgForm({ ...progForm, batchPlace: e.target.value })}
                        className="w-full h-10 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                      />
                    </div>
                    <div>
                      <label className="block font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1">Sisa Kursi</label>
                      <input
                        type="number"
                        min={0}
                        required
                        value={progForm.batchSeats}
                        onChange={(e) => setProgForm({ ...progForm, batchSeats: Number(e.target.value) })}
                        className="w-full h-10 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] tabular-nums focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                      />
                    </div>

                    <div className="md:col-span-3">
                      <label className="block font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1">Ringkasan Capaian Peserta</label>
                      <textarea
                        rows={2}
                        value={progForm.outcome}
                        onChange={(e) => setProgForm({ ...progForm, outcome: e.target.value })}
                        placeholder="Kemampuan utama yang dikuasai peserta setelah menyelesaikan program..."
                        className="w-full p-2.5 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                      />
                    </div>
                  </div>

                  <div className="flex flex-wrap items-center justify-between gap-3 pt-2 border-t border-[#DFD5C3] dark:border-[#1F365B]">
                    <div className="text-xs text-[#3E4F69] dark:text-[#C7BFAF] tabular-nums">
                      Total Biaya Publik:{' '}
                      <strong className="text-[#0E1F38] dark:text-[#F4EFE6] text-sm">
                        {formatRupiah(computedProgTotal)}
                      </strong>
                      {progForm.scheme === 'bnsp' && (
                        <span className="ml-2 text-[#637083] dark:text-[#8FA0B8]">
                          (Uji {formatRupiah(progForm.feeUji)} + Latih {formatRupiah(progForm.feeLatih)})
                        </span>
                      )}
                    </div>
                    <button
                      type="submit"
                      className="h-10 px-5 rounded-lg bg-[#E05A1E] dark:bg-[#F27435] text-white dark:text-[#0A1628] text-xs font-semibold hover:bg-[#C94B14] dark:hover:bg-[#FF8A4F] transition-colors cursor-pointer"
                    >
                      {editingProgramId ? 'Simpan Perubahan' : 'Simpan Program Baru'}
                    </button>
                  </div>
                </form>
              )}

              <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                {programs.map((p) => (
                  <div
                    key={p.id}
                    className="bg-[#FDFBF7] dark:bg-[#11223D] border border-[#DFD5C3] dark:border-[#1F365B] rounded-xl p-5 flex flex-col gap-3 shadow-[0_1px_2px_rgba(14,31,56,0.04)]"
                  >
                    <div className="flex items-start justify-between gap-3">
                      <div>
                        <span className="font-mono text-[10.5px] uppercase tracking-wider text-[#B84310] dark:text-[#F5935A] font-semibold">
                          {p.regCode} &middot; {p.scheme.toUpperCase()} &middot; {p.catLabel}
                        </span>
                        <h3 className="text-sm font-bold text-[#0E1F38] dark:text-[#F4EFE6] mt-0.5">
                          {p.title}
                        </h3>
                      </div>
                      <span className="text-sm font-bold tabular-nums text-[#0E1F38] dark:text-[#F4EFE6] shrink-0">
                        {formatRupiah(p.price)}
                      </span>
                    </div>

                    {p.batches[0] && (
                      <div className="text-xs text-[#3E4F69] dark:text-[#C7BFAF] flex items-center justify-between py-2 border-y border-[#DFD5C3] dark:border-[#1F365B]">
                        <span>{p.batches[0].label} · {p.batches[0].place}</span>
                        <span className="font-mono font-semibold text-emerald-700 dark:text-emerald-400 tabular-nums">
                          {p.batches[0].seats} kursi
                        </span>
                      </div>
                    )}

                    <div className="flex items-center justify-between gap-2 text-xs">
                      <button
                        type="button"
                        onClick={() =>
                          void onSaveProgram({ ...p, active: !p.active }, false).then(() =>
                            showToast(`Program ${p.title} ${!p.active ? 'diaktifkan' : 'disembunyikan'}.`)
                          )
                        }
                        className={`font-medium cursor-pointer ${
                          p.active ? 'text-emerald-700 dark:text-emerald-400' : 'text-[#637083] dark:text-[#8FA0B8]'
                        }`}
                      >
                        {p.active ? 'Aktif di Katalog' : 'Nonaktif'}
                      </button>

                      <div className="flex items-center gap-2">
                        <button
                          type="button"
                          onClick={() => startEditProgram(p)}
                          className="h-8 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] text-[#0E1F38] dark:text-[#EDE4D3] font-medium hover:bg-[#EAE2D3] dark:hover:bg-[#172C4D] transition-colors cursor-pointer"
                        >
                          Edit
                        </button>
                        {confirmDeleteId === p.id ? (
                          <div className="inline-flex items-center gap-1">
                            <button
                              type="button"
                              onClick={() => {
                                setConfirmDeleteId(null);
                                void onDeleteProgram(p.id).then(() =>
                                  showToast(`Program ${p.title} dihapus.`)
                                );
                              }}
                              className="h-8 px-2.5 rounded-lg bg-red-600 text-white font-semibold hover:bg-red-700 cursor-pointer"
                            >
                              Ya, Hapus
                            </button>
                            <button
                              type="button"
                              onClick={() => setConfirmDeleteId(null)}
                              className="h-8 px-2 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] text-[#637083] dark:text-[#8FA0B8] hover:text-[#0E1F38] dark:hover:text-[#F4EFE6] cursor-pointer"
                            >
                              Batal
                            </button>
                          </div>
                        ) : (
                          <button
                            type="button"
                            onClick={() => setConfirmDeleteId(p.id)}
                            aria-label={`Hapus ${p.title}`}
                            className="h-8 w-8 rounded-lg border border-[#DFD5C3] dark:border-[#2C4770] text-[#637083] dark:text-[#8FA0B8] hover:text-red-600 dark:hover:text-red-400 flex items-center justify-center transition-colors cursor-pointer"
                          >
                            <Trash2 className="w-3.5 h-3.5" />
                          </button>
                        )}
                      </div>
                    </div>
                  </div>
                ))}
              </div>
            </div>
          )}

          {/* TAB 4: CERTIFICATES ISSUER & REGISTRY */}
          {activeTab === 'certificates' && (
            <div className="grid grid-cols-1 xl:grid-cols-[minmax(0,0.95fr)_minmax(0,1.05fr)] gap-5 items-start">
              {/* Issuer Form */}
              <form
                onSubmit={(e) => void handleIssueCertSubmit(e)}
                className="bg-[#FDFBF7] dark:bg-[#11223D] border border-[#DFD5C3] dark:border-[#1F365B] rounded-xl p-5 space-y-4 shadow-[0_1px_2px_rgba(14,31,56,0.04)]"
              >
                <div>
                  <h2 className="text-sm font-bold text-[#0E1F38] dark:text-[#F4EFE6]">
                    Terbitkan Sertifikat BNSP Baru
                  </h2>
                  <p className="text-xs text-[#637083] dark:text-[#8FA0B8] mt-0.5">
                    Sertifikat langsung dapat diverifikasi pada portal publik beserta cap SHA-256.
                  </p>
                </div>

                <div className="space-y-3 text-xs">
                  <div>
                    <div className="flex items-center justify-between gap-2 mb-1">
                      <label htmlFor="cId" className="block font-medium text-[#1D2D46] dark:text-[#EDE4D3]">
                        ID Sertifikat (DMI-BNSP-YYYY-XX-NNNN)
                      </label>
                      <span className="font-mono text-[10.5px] font-semibold uppercase tracking-wide text-[#B84310] dark:text-[#F5935A]">
                        {autoCertId ? 'Otomatis' : 'Manual'}
                      </span>
                    </div>
                    <div className="flex gap-2">
                      <input
                        id="cId"
                        data-testid="cert-issue-id"
                        value={certForm.certId}
                        onChange={(e) => {
                          setAutoCertId(false);
                          setCertForm({ ...certForm, certId: e.target.value.toUpperCase() });
                        }}
                        className="flex-1 min-w-0 h-10 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] font-mono uppercase focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                      />
                      <button
                        type="button"
                        data-testid="cert-id-auto-btn"
                        onClick={() => {
                          setAutoCertId(true);
                          const code = inferSchemeRegCode(certForm.scheme, programs);
                          setCertForm((prev) => ({
                            ...prev,
                            certId: computeNextCertificateId(certificates, code, prev.issued),
                          }));
                        }}
                        title="Buat nomor ID otomatis berikutnya berdasarkan skema & tahun"
                        className="inline-flex items-center gap-1.5 h-10 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-[#F5F0E6]/80 dark:bg-[#172C4D] text-[#0E1F38] dark:text-[#EDE4D3] font-medium hover:bg-[#EAE2D3] dark:hover:bg-[#1F365B] transition-colors cursor-pointer shrink-0"
                      >
                        <RefreshCw className="w-3.5 h-3.5" />
                        <span>Auto</span>
                      </button>
                    </div>
                    <p className="mt-1 text-[11px] text-[#637083] dark:text-[#8FA0B8]">
                      Otomatis mengikuti kode skema &amp; tahun terbit (tetap bisa diubah manual).
                    </p>
                  </div>
                  <div>
                    <label htmlFor="cHolder" className="block font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1">
                      Nama Pemegang Sertifikat
                    </label>
                    <input
                      id="cHolder"
                      data-testid="cert-issue-holder"
                      value={certForm.holder}
                      onChange={(e) => setCertForm({ ...certForm, holder: e.target.value })}
                      placeholder="Nama lengkap sesuai KTP"
                      className="w-full h-10 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] placeholder:text-[#637083] dark:placeholder:text-[#8FA0B8] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                    />
                  </div>
                  <div className="grid grid-cols-2 gap-3">
                    <div>
                      <label htmlFor="cScheme" className="block font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1">
                        Skema Kompetensi
                      </label>
                      <input
                        id="cScheme"
                        list="certSchemeSuggestions"
                        value={certForm.scheme}
                        onChange={(e) => {
                          const nextScheme = e.target.value;
                          const matchedProg = programs.find(
                            (p) => p.title.toLowerCase() === nextScheme.trim().toLowerCase()
                          );
                          setCertForm((prev) => ({
                            ...prev,
                            scheme: nextScheme,
                            unitGroup: matchedProg?.unitGroup || prev.unitGroup,
                          }));
                        }}
                        className="w-full h-10 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                      />
                      <datalist id="certSchemeSuggestions">
                        {programs.map((p) => (
                          <option key={p.id} value={p.title} />
                        ))}
                      </datalist>
                    </div>
                    <div>
                      <label htmlFor="cGroup" className="block font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1">
                        Grup Unit SKKNI
                      </label>
                      <input
                        id="cGroup"
                        value={certForm.unitGroup}
                        onChange={(e) => setCertForm({ ...certForm, unitGroup: e.target.value })}
                        className="w-full h-10 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] font-mono focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                      />
                    </div>
                  </div>
                  <div className="grid grid-cols-2 gap-3">
                    <div>
                      <label htmlFor="cIssued" className="block font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1">
                        Tanggal Terbit (Berlaku 3 Thn)
                      </label>
                      <input
                        id="cIssued"
                        type="date"
                        value={certForm.issued}
                        onChange={(e) => setCertForm({ ...certForm, issued: e.target.value })}
                        className="w-full h-10 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                      />
                    </div>
                    <div>
                      <label htmlFor="cRegBnsp" className="block font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1">
                        No. Registrasi Asesor BNSP
                      </label>
                      <input
                        id="cRegBnsp"
                        value={certForm.regBnsp}
                        onChange={(e) => setCertForm({ ...certForm, regBnsp: e.target.value })}
                        className="w-full h-10 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] font-mono focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                      />
                    </div>
                  </div>
                  <div>
                    <div className="flex items-center justify-between gap-2 mb-1">
                      <label htmlFor="cAssessor" className="block font-medium text-[#1D2D46] dark:text-[#EDE4D3]">
                        Asesor Penguji
                      </label>
                      {!isAddingCustomAssessor && (
                        <button
                          type="button"
                          data-testid="cert-add-assessor-toggle"
                          onClick={() => {
                            setIsAddingCustomAssessor(true);
                            setCustomAssessorDraft('');
                          }}
                          className="inline-flex items-center gap-1 text-[11px] font-semibold text-[#B84310] dark:text-[#F5935A] hover:underline cursor-pointer"
                        >
                          <UserPlus className="w-3 h-3" />
                          <span>Tambah Custom</span>
                        </button>
                      )}
                    </div>
                    <select
                      id="cAssessor"
                      data-testid="cert-assessor-select"
                      value={isAddingCustomAssessor ? CUSTOM_ASSESSOR_VALUE : certForm.assessor}
                      onChange={(e) => {
                        if (e.target.value === CUSTOM_ASSESSOR_VALUE) {
                          setIsAddingCustomAssessor(true);
                          setCustomAssessorDraft('');
                        } else {
                          setIsAddingCustomAssessor(false);
                          setCertForm({ ...certForm, assessor: e.target.value });
                        }
                      }}
                      className="w-full h-10 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                    >
                      {assessorOptions.map((name) => (
                        <option key={name} value={name}>
                          {name}
                        </option>
                      ))}
                      <option value={CUSTOM_ASSESSOR_VALUE}>
                        + Tambah Asesor Baru (Custom)...
                      </option>
                    </select>

                    {isAddingCustomAssessor && (
                      <div className="mt-2 p-3 rounded-lg bg-[#EAE2D3]/70 dark:bg-[#0C1A30] border border-[#DFD5C3] dark:border-[#2C4770] space-y-2">
                        <label
                          htmlFor="cCustomAssessor"
                          className="block text-[11px] font-medium text-[#3E4F69] dark:text-[#C7BFAF]"
                        >
                          Nama &amp; Gelar Asesor Baru
                        </label>
                        <div className="flex gap-2">
                          <input
                            id="cCustomAssessor"
                            type="text"
                            autoFocus
                            data-testid="cert-custom-assessor-input"
                            value={customAssessorDraft}
                            onChange={(e) => setCustomAssessorDraft(e.target.value)}
                            onKeyDown={(e) => {
                              if (e.key === 'Enter') {
                                e.preventDefault();
                                const saved = saveCustomAssessorToList(customAssessorDraft);
                                if (saved) showToast(`Asesor "${saved}" ditambahkan ke daftar.`);
                              }
                            }}
                            placeholder="Contoh: Dr. Budi Santoso, M.Kom."
                            className="flex-1 min-w-0 h-9 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#11223D] text-xs text-[#0E1F38] dark:text-[#F4EFE6] placeholder:text-[#637083] dark:placeholder:text-[#8FA0B8] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                          />
                          <button
                            type="button"
                            data-testid="cert-custom-assessor-save"
                            onClick={() => {
                              const saved = saveCustomAssessorToList(customAssessorDraft);
                              if (saved) showToast(`Asesor "${saved}" ditambahkan ke daftar.`);
                            }}
                            className="h-9 px-3 rounded-lg bg-[#0E1F38] dark:bg-[#EDE4D3] text-[#FDFBF7] dark:text-[#0A1628] text-[11.5px] font-semibold hover:opacity-90 cursor-pointer shrink-0"
                          >
                            Simpan
                          </button>
                          <button
                            type="button"
                            onClick={() => {
                              setIsAddingCustomAssessor(false);
                              setCustomAssessorDraft('');
                            }}
                            className="h-9 px-2.5 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] text-[11.5px] text-[#3E4F69] dark:text-[#C7BFAF] hover:text-[#0E1F38] dark:hover:text-[#F4EFE6] cursor-pointer shrink-0"
                          >
                            Batal
                          </button>
                        </div>
                      </div>
                    )}
                  </div>
                </div>

                {liveDigestPreview && (
                  <div className="p-3 rounded-lg bg-[#EAE2D3] dark:bg-[#172C4D] border border-[#DFD5C3] dark:border-[#1F365B]">
                    <div className="font-mono text-[10px] uppercase tracking-wider text-[#637083] dark:text-[#8FA0B8] mb-1">
                      Pratinjau Cap SHA-256 ({formatIndonesianDate(certForm.issued)} s/d{' '}
                      {formatIndonesianDate(addYearsIso(certForm.issued, 3))})
                    </div>
                    <div className="font-mono text-[11px] break-all text-[#0E1F38] dark:text-[#F5935A]">
                      {groupHash(liveDigestPreview)}
                    </div>
                  </div>
                )}

                {certError && (
                  <p className="text-xs text-red-600 dark:text-red-400">{certError}</p>
                )}

                <button
                  type="submit"
                  disabled={issuingCert}
                  data-testid="cert-issue-submit"
                  className="w-full h-11 rounded-lg bg-[#E05A1E] dark:bg-[#F27435] text-white dark:text-[#0A1628] text-xs font-semibold hover:bg-[#C94B14] dark:hover:bg-[#FF8A4F] disabled:opacity-60 transition-colors cursor-pointer"
                >
                  {issuingCert ? 'Menerbitkan...' : 'Terbitkan Sertifikat & Simpan'}
                </button>
              </form>

              {/* Issued Certificates Registry */}
              <div className="bg-[#FDFBF7] dark:bg-[#11223D] border border-[#DFD5C3] dark:border-[#1F365B] rounded-xl overflow-hidden shadow-[0_1px_2px_rgba(14,31,56,0.04)]">
                <div className="px-5 py-4 border-b border-[#DFD5C3] dark:border-[#1F365B] flex items-center justify-between">
                  <h2 className="text-sm font-bold text-[#0E1F38] dark:text-[#F4EFE6]">
                    Registri Sertifikat ({certificates.length})
                  </h2>
                </div>
                <div className="divide-y divide-[#DFD5C3] dark:divide-[#1F365B]">
                  {certificates.map((c) => (
                    <div key={c.certId} className="p-4 space-y-2 text-xs">
                      <div className="flex items-center justify-between gap-2">
                        <code className="font-mono font-bold text-[#B84310] dark:text-[#F5935A]">
                          {c.certId}
                        </code>
                        <span
                          className={`font-mono text-[10.5px] uppercase font-semibold ${
                            c.status === 'active'
                              ? 'text-emerald-700 dark:text-emerald-400'
                              : 'text-amber-700 dark:text-amber-400'
                          }`}
                        >
                          {c.status === 'active' ? 'Aktif' : 'Dicabut'}
                        </span>
                      </div>
                      <div className="font-semibold text-sm text-[#0E1F38] dark:text-[#F4EFE6]">
                        {c.holder}
                      </div>
                      <div className="text-[#3E4F69] dark:text-[#C7BFAF]">
                        {c.scheme} ({c.unitGroup}) &middot; {c.issuedLabel} s/d {c.validLabel}
                      </div>
                      <div className="flex flex-wrap items-center gap-2.5 pt-1.5">
                        <button
                          type="button"
                          disabled={exportingPdfId === c.certId}
                          onClick={() => void handleExportCertPdf(c)}
                          data-testid={`export-pdf-${c.certId}`}
                          className="inline-flex items-center gap-1.5 h-8 px-3 rounded-lg bg-[#0E1F38] dark:bg-[#EDE4D3] text-[#FDFBF7] dark:text-[#0A1628] text-[11.5px] font-semibold hover:bg-[#183157] dark:hover:bg-[#F7F1E6] disabled:opacity-60 transition-colors cursor-pointer"
                        >
                          <FileDown className="w-3.5 h-3.5" />
                          <span>
                            {exportingPdfId === c.certId ? 'Menyiapkan PDF...' : 'Unduh PDF'}
                          </span>
                        </button>
                        <button
                          type="button"
                          onClick={() => onOpenPublicVerify(c.certId)}
                          data-testid={`verify-issued-${c.certId}`}
                          className="h-8 px-2.5 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] text-[#0E1F38] dark:text-[#EDE4D3] font-semibold hover:bg-[#EAE2D3] dark:hover:bg-[#172C4D] transition-colors cursor-pointer"
                        >
                          Pratinjau Verifikasi (WebP)
                        </button>
                        <button
                          type="button"
                          onClick={() =>
                            void onToggleCertificateStatus(
                              c.certId,
                              c.status === 'active' ? 'revoked' : 'active'
                            ).then(() =>
                              showToast(
                                `Status ${c.certId} diubah ke ${c.status === 'active' ? 'Dicabut' : 'Aktif'}.`
                              )
                            )
                          }
                          className="text-[#637083] dark:text-[#8FA0B8] hover:text-[#0E1F38] dark:hover:text-[#F4EFE6] font-medium cursor-pointer ml-auto"
                        >
                          {c.status === 'active' ? 'Cabut Sertifikat' : 'Aktifkan Kembali'}
                        </button>
                      </div>
                    </div>
                  ))}
                </div>
              </div>
            </div>
          )}

          {/* TAB 5: INBOX & ADMIN ALLOWLIST */}
          {activeTab === 'inbox' && (
            <div className="grid grid-cols-1 xl:grid-cols-[minmax(0,1.25fr)_minmax(0,0.75fr)] gap-5 items-start">
              {/* Contact Inquiries */}
              <div className="bg-[#FDFBF7] dark:bg-[#11223D] border border-[#DFD5C3] dark:border-[#1F365B] rounded-xl overflow-hidden shadow-[0_1px_2px_rgba(14,31,56,0.04)]">
                <div className="px-5 py-4 border-b border-[#DFD5C3] dark:border-[#1F365B]">
                  <h2 className="text-sm font-bold text-[#0E1F38] dark:text-[#F4EFE6]">
                    Kotak Masuk Pesan Admisi ({inquiries.length})
                  </h2>
                </div>
                <div className="divide-y divide-[#DFD5C3] dark:divide-[#1F365B]">
                  {inquiries.map((inq) => (
                    <div key={inq.id} className="p-5 space-y-2.5 text-xs">
                      <div className="flex flex-wrap items-center justify-between gap-2">
                        <div>
                          <span className="font-bold text-sm text-[#0E1F38] dark:text-[#F4EFE6]">
                            {inq.name}
                          </span>
                          <span className="ml-2 text-[#637083] dark:text-[#8FA0B8]">
                            {inq.email}
                          </span>
                        </div>
                        <select
                          aria-label={`Status pesan dari ${inq.name}`}
                          value={inq.status}
                          onChange={(e) =>
                            void onUpdateInquiryStatus(
                              inq.id,
                              e.target.value as InquiryStatus
                            ).then(() => showToast('Status pesan diperbarui.'))
                          }
                          className="h-8 px-2.5 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] text-xs font-medium focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                        >
                          <option value="new">Baru</option>
                          <option value="in_progress">Diproses</option>
                          <option value="resolved">Selesai</option>
                        </select>
                      </div>
                      <div className="font-mono text-[10.5px] uppercase tracking-wider text-[#B84310] dark:text-[#F5935A] font-semibold">
                        Topik: {inq.topic || 'Umum'}
                      </div>
                      <p className="text-[13px] leading-relaxed text-[#1D2D46] dark:text-[#EDE4D3] whitespace-pre-line">
                        {inq.message}
                      </p>
                    </div>
                  ))}
                  {inquiries.length === 0 && (
                    <div className="p-8 text-center text-xs text-[#637083] dark:text-[#8FA0B8]">
                      Belum ada pesan masuk dari formulir kontak publik.
                    </div>
                  )}
                </div>
              </div>

              {/* Admin Access Allowlist */}
              <div className="bg-[#FDFBF7] dark:bg-[#11223D] border border-[#DFD5C3] dark:border-[#1F365B] rounded-xl p-5 space-y-4 shadow-[0_1px_2px_rgba(14,31,56,0.04)]">
                <div className="flex items-center gap-2">
                  <ShieldCheck className="w-4 h-4 text-[#B84310] dark:text-[#F5935A]" />
                  <h2 className="text-sm font-bold text-[#0E1F38] dark:text-[#F4EFE6]">
                    Daftar Akses Administrator
                  </h2>
                </div>
                <p className="text-xs text-[#3E4F69] dark:text-[#C7BFAF] leading-relaxed">
                  Hanya akun terverifikasi yang terdaftar di sini yang berhak mengubah katalog, pendaftaran, dan menerbitkan sertifikat BNSP.
                </p>

                <div className="space-y-2">
                  {admins.map((a) => (
                    <div
                      key={a.uid}
                      className="p-3 rounded-lg bg-[#EAE2D3] dark:bg-[#172C4D] border border-[#DFD5C3] dark:border-[#1F365B] flex items-center justify-between gap-2 text-xs"
                    >
                      <div className="min-w-0">
                        <div className="font-semibold text-[#0E1F38] dark:text-[#F4EFE6] truncate">
                          {a.email}
                        </div>
                        <div className="text-[11px] text-[#637083] dark:text-[#8FA0B8] truncate">
                          {a.label} &middot; <span className="font-mono">{a.uid}</span>
                        </div>
                      </div>
                      {a.uid !== 'super-admin-bootstrap' && (
                        <button
                          type="button"
                          onClick={() =>
                            void onRemoveAdmin(a.uid).then(() =>
                              showToast(`Akses admin ${a.email} dicabut.`)
                            )
                          }
                          aria-label={`Cabut admin ${a.email}`}
                          className="text-[#637083] dark:text-[#8FA0B8] hover:text-red-600 dark:hover:text-red-400 p-1 cursor-pointer"
                        >
                          <Trash2 className="w-3.5 h-3.5" />
                        </button>
                      )}
                    </div>
                  ))}
                </div>

                <form
                  onSubmit={(e) => {
                    e.preventDefault();
                    if (!newAdminForm.uid.trim() || !newAdminForm.email.trim()) return;
                    void onAddAdmin(newAdminForm).then(() => {
                      setNewAdminForm({ uid: '', email: '', label: '' });
                      showToast('Administrator baru ditambahkan ke daftar izin.');
                    });
                  }}
                  className="pt-3 border-t border-[#DFD5C3] dark:border-[#1F365B] space-y-2.5 text-xs"
                >
                  <div className="font-semibold text-[#0E1F38] dark:text-[#F4EFE6]">
                    Tambah Admin Baru
                  </div>
                  <input
                    required
                    value={newAdminForm.uid}
                    onChange={(e) => setNewAdminForm({ ...newAdminForm, uid: e.target.value })}
                    placeholder="ID pengguna (users.uid)"
                    className="w-full h-9 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] placeholder:text-[#637083] dark:placeholder:text-[#8FA0B8] font-mono focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                  />
                  <input
                    required
                    type="email"
                    value={newAdminForm.email}
                    onChange={(e) => setNewAdminForm({ ...newAdminForm, email: e.target.value })}
                    placeholder="Email akun terdaftar"
                    className="w-full h-9 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] placeholder:text-[#637083] dark:placeholder:text-[#8FA0B8] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                  />
                  <input
                    required
                    value={newAdminForm.label}
                    onChange={(e) => setNewAdminForm({ ...newAdminForm, label: e.target.value })}
                    placeholder="Jabatan (contoh: Staf Admisi TUK)"
                    className="w-full h-9 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-[#0E1F38] dark:text-[#F4EFE6] placeholder:text-[#637083] dark:placeholder:text-[#8FA0B8] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                  />
                  <button
                    type="submit"
                    className="w-full h-9 rounded-lg bg-[#0E1F38] dark:bg-[#EDE4D3] text-[#FDFBF7] dark:text-[#0A1628] font-semibold hover:bg-[#183157] dark:hover:bg-[#F7F1E6] transition-colors cursor-pointer"
                  >
                    Tambahkan Admin
                  </button>
                </form>
              </div>
            </div>
          )}
        </main>
      </div>
    </div>
  );
};
