import React, { useEffect, useMemo, useState } from 'react';
import {
  Check,
  Copy,
  Lock,
  Search,
  ShieldCheck,
  X,
} from 'lucide-react';
import type { AffiliationType, Program, Registration } from '../types/domain';
import {
  filterPrograms,
  formatRupiah,
  validateRegistrationInput,
} from '../utils/crypto';

type FilterKey = 'all' | 'bnsp' | 'data' | 'rpl' | 'bisnis';

interface CatalogSectionProps {
  programs: Program[];
  defaultName?: string;
  defaultEmail?: string;
  onOpenVerify: () => void;
  onRegister: (input: {
    program: Program;
    batchIndex: number;
    name: string;
    email: string;
    phone: string;
    affiliation: AffiliationType;
  }) => Promise<Registration>;
}

const FILTER_OPTIONS: { key: FilterKey; label: string }[] = [
  { key: 'all', label: 'Semua' },
  { key: 'bnsp', label: 'Sertifikasi BNSP' },
  { key: 'data', label: 'Data & BI' },
  { key: 'rpl', label: 'Rekayasa Perangkat Lunak' },
  { key: 'bisnis', label: 'Manajemen & Bisnis' },
];

export const CatalogSection: React.FC<CatalogSectionProps> = ({
  programs,
  defaultName = '',
  defaultEmail = '',
  onOpenVerify,
  onRegister,
}) => {
  const [filter, setFilter] = useState<FilterKey>('all');
  const [query, setQuery] = useState('');
  const [drawerProgram, setDrawerProgram] = useState<Program | null>(null);
  const [selectedBatchIdx, setSelectedBatchIdx] = useState(0);

  // Registration modal state
  const [regProgram, setRegProgram] = useState<Program | null>(null);
  const [regBatchIdx, setRegBatchIdx] = useState(0);
  const [regName, setRegName] = useState(defaultName);
  const [regEmail, setRegEmail] = useState(defaultEmail);
  const [regPhone, setRegPhone] = useState('');
  const [regAffiliation, setRegAffiliation] = useState<AffiliationType>('Umum');
  const [regAgree, setRegAgree] = useState(false);
  const [regErrors, setRegErrors] = useState<{
    name?: string;
    email?: string;
    phone?: string;
    agree?: string;
  }>({});
  const [regSubmitting, setRegSubmitting] = useState(false);
  const [regSubmitErr, setRegSubmitErr] = useState('');
  const [regReceipt, setRegReceipt] = useState<Registration | null>(null);
  const [copiedRef, setCopiedRef] = useState(false);

  // Escape key & scroll lock while Drawer or Registration Modal is open
  useEffect(() => {
    if (!drawerProgram && !regProgram) return;
    const prevOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') {
        if (regProgram) setRegProgram(null);
        else if (drawerProgram) setDrawerProgram(null);
      }
    };
    window.addEventListener('keydown', onKeyDown);
    return () => {
      document.body.style.overflow = prevOverflow;
      window.removeEventListener('keydown', onKeyDown);
    };
  }, [drawerProgram, regProgram]);

  const activePrograms = useMemo(() => programs.filter((p) => p.active), [programs]);
  const visible = useMemo(
    () => filterPrograms(activePrograms, filter, query),
    [activePrograms, filter, query]
  );

  const counts = useMemo(
    () => ({
      all: activePrograms.length,
      bnsp: activePrograms.filter((p) => p.scheme === 'bnsp').length,
      data: activePrograms.filter((p) => p.cat === 'data').length,
      rpl: activePrograms.filter((p) => p.cat === 'rpl').length,
      bisnis: activePrograms.filter((p) => p.cat === 'bisnis').length,
    }),
    [activePrograms]
  );

  const openDrawer = (prog: Program) => {
    setDrawerProgram(prog);
    setSelectedBatchIdx(0);
  };

  const openRegisterModal = (prog: Program, batchIdx: number) => {
    setDrawerProgram(null);
    setRegProgram(prog);
    setRegBatchIdx(batchIdx);
    setRegName(defaultName);
    setRegEmail(defaultEmail);
    setRegPhone('');
    setRegAffiliation('Umum');
    setRegAgree(false);
    setRegErrors({});
    setRegSubmitErr('');
    setRegReceipt(null);
  };

  const handleRegisterSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!regProgram) return;
    setRegSubmitErr('');
    const validation = validateRegistrationInput({
      name: regName,
      email: regEmail,
      phone: regPhone,
      agree: regAgree,
    });
    setRegErrors(validation.errors);
    if (!validation.valid) return;

    setRegSubmitting(true);
    try {
      const receipt = await onRegister({
        program: regProgram,
        batchIndex: regBatchIdx,
        name: regName.trim(),
        email: regEmail.trim(),
        phone: regPhone.trim(),
        affiliation: regAffiliation,
      });
      setRegReceipt(receipt);
    } catch {
      setRegSubmitErr('Pendaftaran gagal disimpan. Periksa koneksi atau coba beberapa saat lagi.');
    } finally {
      setRegSubmitting(false);
    }
  };

  const copyRefCode = async (code: string) => {
    try {
      await navigator.clipboard.writeText(code);
    } catch {
      // Fallback ignored
    }
    setCopiedRef(true);
    window.setTimeout(() => setCopiedRef(false), 1800);
  };

  return (
    <section
      id="katalog"
      className="scroll-mt-20 py-14 lg:py-16 border-b border-[#DFD5C3] dark:border-[#1F365B]"
    >
      <div className="max-w-[1160px] mx-auto px-5">
        {/* Catalog Header */}
        <div className="flex flex-col lg:flex-row lg:items-end justify-between gap-6 pb-6 mb-6 border-b border-[#DFD5C3] dark:border-[#1F365B]">
          <div className="max-w-[640px]">
            <span className="block font-mono text-[11px] uppercase tracking-[0.08em] text-[#B84310] dark:text-[#F5935A] font-semibold mb-2">
              02 &middot; Katalog Skema &middot; TUK-2121-067
            </span>
            <h2 className="text-[26px] sm:text-[34px] font-bold tracking-[-0.03em] leading-[1.15] text-[#0E1F38] dark:text-[#F4EFE6] mb-2">
              Katalog Program Sertifikasi &amp; Pelatihan
            </h2>
            <p className="text-[14px] leading-relaxed text-[#3E4F69] dark:text-[#C7BFAF]">
              Skema sertifikasi BNSP berbasis SKKNI dan pelatihan teknis mandiri. Pelaksanaan teori online dan uji kompetensi tatap muka di laboratorium TUK Bekasi.
            </p>
          </div>

          <div className="flex flex-wrap items-center gap-4 shrink-0">
            <div className="text-left">
              <span className="block font-mono text-[10px] uppercase tracking-wider text-[#637083] dark:text-[#8FA0B8]">
                Lisensi BNSP
              </span>
              <span className="font-mono text-[12.5px] font-semibold text-[#0E1F38] dark:text-[#F4EFE6]">
                BNSP-LSP-2121-ID
              </span>
            </div>
            <div className="h-7 w-px bg-[#DFD5C3] dark:bg-[#1F365B] hidden sm:block" />
            <button
              type="button"
              onClick={onOpenVerify}
              className="inline-flex items-center gap-2 h-10 px-4 rounded-lg bg-[#0E1F38] dark:bg-[#EDE4D3] text-[#FDFBF7] dark:text-[#0A1628] text-[13px] font-semibold hover:bg-[#183157] dark:hover:bg-[#F7F1E6] transition-colors cursor-pointer"
            >
              <ShieldCheck className="w-4 h-4" />
              <span>Cek Sertifikat</span>
            </button>
          </div>
        </div>

        {/* Search & Filter Controls */}
        <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-3.5 mb-4">
          <div className="relative w-full lg:max-w-[340px]">
            <Search className="w-4 h-4 text-[#637083] dark:text-[#8FA0B8] absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
            <input
              type="search"
              value={query}
              onChange={(e) => setQuery(e.target.value)}
              data-testid="catalog-search-input"
              placeholder="Cari program, skema, atau kode unit..."
              aria-label="Cari program"
              className="w-full h-11 pl-10 pr-9 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-[#FDFBF7] dark:bg-[#11223D] text-sm text-[#0E1F38] dark:text-[#F4EFE6] placeholder:text-[#637083] dark:placeholder:text-[#8FA0B8] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
            />
            {query && (
              <button
                type="button"
                onClick={() => setQuery('')}
                aria-label="Bersihkan pencarian"
                className="absolute right-2 top-1/2 -translate-y-1/2 w-7 h-7 rounded flex items-center justify-center text-[#637083] dark:text-[#8FA0B8] hover:text-[#0E1F38] dark:hover:text-[#F4EFE6] cursor-pointer"
              >
                <X className="w-4 h-4" />
              </button>
            )}
          </div>

          <div
            role="group"
            aria-label="Filter kategori program"
            className="flex flex-wrap gap-1.5"
          >
            {FILTER_OPTIONS.map((opt) => {
              const active = filter === opt.key;
              return (
                <button
                  key={opt.key}
                  type="button"
                  aria-pressed={active}
                  onClick={() => setFilter(opt.key)}
                  data-testid={`filter-${opt.key}`}
                  className={`inline-flex items-center gap-1.5 h-10 px-3.5 rounded-lg border text-[12.5px] font-medium transition-colors cursor-pointer ${
                    active
                      ? 'bg-[#0E1F38] dark:bg-[#EDE4D3] border-[#0E1F38] dark:border-[#EDE4D3] text-[#FDFBF7] dark:text-[#0A1628]'
                      : 'bg-[#FDFBF7] dark:bg-[#11223D] border-[#DFD5C3] dark:border-[#1F365B] text-[#3E4F69] dark:text-[#C7BFAF] hover:border-[#C9BDA7] dark:hover:border-[#2C4770] hover:text-[#0E1F38] dark:hover:text-[#F4EFE6]'
                  }`}
                >
                  <span>{opt.label}</span>
                  <span
                    className={`font-mono text-[11px] tabular-nums ${
                      active ? 'opacity-80' : 'text-[#637083] dark:text-[#8FA0B8]'
                    }`}
                  >
                    {counts[opt.key]}
                  </span>
                </button>
              );
            })}
          </div>
        </div>

        <p aria-live="polite" className="text-[12.5px] text-[#637083] dark:text-[#8FA0B8] mb-5">
          Menampilkan <strong className="text-[#0E1F38] dark:text-[#F4EFE6] tabular-nums">{visible.length}</strong> dari{' '}
          <span className="tabular-nums">{activePrograms.length}</span> program
          {query.trim() ? ` untuk "${query.trim()}"` : ''}
        </p>

        {/* Catalog Grid */}
        {visible.length === 0 ? (
          <div className="bg-[#FDFBF7] dark:bg-[#11223D] border border-[#DFD5C3] dark:border-[#1F365B] rounded-xl p-10 text-center">
            <h3 className="text-base font-semibold text-[#0E1F38] dark:text-[#F4EFE6] mb-1.5">
              Tidak ada program yang cocok
            </h3>
            <p className="text-sm text-[#3E4F69] dark:text-[#C7BFAF] max-w-md mx-auto mb-5">
              Ubah kata kunci atau pilih kategori lain. Pencarian mencakup judul, kode unit SKKNI, dan deskripsi kompetensi.
            </p>
            <button
              type="button"
              onClick={() => {
                setFilter('all');
                setQuery('');
              }}
              className="inline-flex items-center h-10 px-4 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] text-sm font-medium text-[#0E1F38] dark:text-[#F4EFE6] hover:bg-[#EAE2D3] dark:hover:bg-[#172C4D] cursor-pointer"
            >
              Reset filter
            </button>
          </div>
        ) : (
          <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
            {visible.map((p, idx) => {
              const nextBatch = p.batches[0];
              const lowSeats = nextBatch && nextBatch.seats <= 5;
              return (
                <article
                  key={p.id}
                  data-testid={`program-card-${p.id}`}
                  className="flex flex-col bg-[#FDFBF7] dark:bg-[#11223D] border border-[#DFD5C3] dark:border-[#1F365B] hover:border-[#C9BDA7] dark:hover:border-[#2C4770] rounded-xl p-5 shadow-[0_1px_2px_rgba(14,31,56,0.04)] hover:-translate-y-0.5 hover:shadow-md transition-all"
                >
                  <div className="flex items-center justify-between gap-2 mb-3">
                    <span
                      className={`font-mono text-[10.5px] uppercase tracking-[0.06em] font-semibold ${
                        p.scheme === 'bnsp'
                          ? 'text-[#B84310] dark:text-[#F5935A]'
                          : 'text-[#3E4F69] dark:text-[#8FA0B8]'
                      }`}
                    >
                      {p.scheme === 'bnsp' ? 'Sertifikasi BNSP · SKKNI' : 'Pelatihan Mandiri · Non-BNSP'}
                    </span>
                    <span className="font-mono text-[11px] text-[#8FA0B8] tabular-nums">
                      {String(idx + 1).padStart(2, '0')}
                    </span>
                  </div>

                  <h3 className="text-[17px] font-semibold tracking-tight text-[#0E1F38] dark:text-[#F4EFE6] leading-snug mb-1.5">
                    {p.title}
                  </h3>
                  <p className="text-[12px] text-[#637083] dark:text-[#8FA0B8] mb-4">
                    {p.catLabel} &middot;{' '}
                    {p.scheme === 'bnsp'
                      ? `${p.unitGroup} · ${p.jp} JP · ${p.units.length} unit`
                      : `Workshop · ${p.jp} JP · ${p.curriculum.length} sesi`}
                  </p>

                  {nextBatch && (
                    <div className="grid grid-cols-2 gap-3 py-3 border-y border-[#DFD5C3] dark:border-[#1F365B] text-[12px] mb-3.5">
                      <div>
                        <span className="block text-[10.5px] font-mono uppercase tracking-wide text-[#637083] dark:text-[#8FA0B8] mb-0.5">
                          Batch terdekat
                        </span>
                        <span className="block font-semibold text-[#0E1F38] dark:text-[#F4EFE6]">
                          {nextBatch.label}
                        </span>
                        <span className="block text-[#637083] dark:text-[#8FA0B8] truncate">
                          {nextBatch.place}
                        </span>
                      </div>
                      <div>
                        <span className="block text-[10.5px] font-mono uppercase tracking-wide text-[#637083] dark:text-[#8FA0B8] mb-0.5">
                          Kuota kursi
                        </span>
                        <span
                          className={`block font-semibold tabular-nums ${
                            lowSeats
                              ? 'text-[#B84310] dark:text-[#F5935A]'
                              : 'text-emerald-700 dark:text-emerald-400'
                          }`}
                        >
                          {nextBatch.seats > 0 ? `Tersisa ${nextBatch.seats} kursi` : 'Penuh'}
                        </span>
                        <span className="block text-[#637083] dark:text-[#8FA0B8] truncate">
                          {p.scheme === 'bnsp' ? 'Online + Uji TUK' : 'Online live'}
                        </span>
                      </div>
                    </div>
                  )}

                  <div className="mt-auto pt-1 flex items-end justify-between gap-3">
                    <div>
                      <span className="block text-[18px] font-bold tracking-tight text-[#0E1F38] dark:text-[#F4EFE6] tabular-nums">
                        {formatRupiah(p.price)}
                      </span>
                      <span className="text-[11px] text-[#637083] dark:text-[#8FA0B8]">
                        per peserta
                      </span>
                    </div>
                    <button
                      type="button"
                      onClick={() => openDrawer(p)}
                      data-testid={`detail-btn-${p.id}`}
                      className="h-10 px-3.5 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-[#F5F0E6]/80 dark:bg-[#172C4D] text-[#0E1F38] dark:text-[#F4EFE6] text-[12.5px] font-semibold hover:border-[#0E1F38] hover:bg-[#EAE2D3] dark:hover:border-[#EDE4D3] dark:hover:bg-[#1F365B] transition-colors cursor-pointer"
                    >
                      Lihat Silabus
                    </button>
                  </div>
                </article>
              );
            })}
          </div>
        )}
      </div>

      {/* Syllabus & Batch Slide-over Drawer */}
      {drawerProgram && (
        <div
          className="fixed inset-0 z-50 flex justify-end bg-[#0A1628]/55 dark:bg-[#050C18]/70 backdrop-blur-md"
          role="dialog"
          aria-modal="true"
          aria-labelledby="drawerTitle"
          onClick={(e) => {
            if (e.target === e.currentTarget) setDrawerProgram(null);
          }}
        >
          <div className="w-full max-w-[600px] h-full bg-[#FDFBF7]/92 dark:bg-[#11223D]/90 backdrop-blur-xl backdrop-saturate-150 border-l border-[#DFD5C3]/80 dark:border-[#2C4770]/70 flex flex-col shadow-[0_24px_64px_rgba(10,22,40,0.28)] dark:shadow-[0_24px_64px_rgba(0,0,0,0.55)]">
            <div className="shrink-0 px-6 py-5 border-b border-[#DFD5C3]/80 dark:border-[#243D66]/80 flex items-start justify-between gap-4">
              <div>
                <span className="block font-mono text-[10.5px] uppercase tracking-[0.07em] font-semibold text-[#B84310] dark:text-[#F5935A] mb-1">
                  {drawerProgram.schemeLabel}
                </span>
                <h2
                  id="drawerTitle"
                  className="text-xl font-bold tracking-tight text-[#0E1F38] dark:text-[#F4EFE6]"
                >
                  {drawerProgram.title}
                </h2>
                <p className="text-xs text-[#637083] dark:text-[#8FA0B8] mt-0.5">
                  {drawerProgram.scheme === 'bnsp' && drawerProgram.unitGroup
                    ? `${drawerProgram.unitGroup} / `
                    : ''}
                  {drawerProgram.jp} JP / {drawerProgram.catLabel}
                </p>
              </div>
              <button
                type="button"
                onClick={() => setDrawerProgram(null)}
                aria-label="Tutup detail silabus"
                className="w-10 h-10 rounded-lg border border-[#DFD5C3] dark:border-[#2C4770] flex items-center justify-center text-[#3E4F69] dark:text-[#8FA0B8] hover:text-[#0E1F38] dark:hover:text-[#F4EFE6] cursor-pointer shrink-0"
              >
                <X className="w-5 h-5" />
              </button>
            </div>

            <div className="flex-1 overflow-y-auto px-6 py-5 space-y-6 text-[13.5px]">
              {/* 6-cell spec grid */}
              <div className="grid grid-cols-2 sm:grid-cols-3 gap-px bg-[#DFD5C3] dark:bg-[#1F365B] border border-[#DFD5C3] dark:border-[#1F365B] rounded-lg overflow-hidden">
                {[
                  { k: 'Durasi', v: `${drawerProgram.jp} JP` },
                  {
                    k: 'Metode',
                    v: drawerProgram.scheme === 'bnsp' ? 'Online + tatap muka' : 'Online live',
                  },
                  { k: 'Batch', v: `${drawerProgram.batches.length} pilihan` },
                  {
                    k: 'Jenis',
                    v: drawerProgram.scheme === 'bnsp' ? 'Asesmen BNSP' : 'Workshop',
                  },
                  {
                    k: 'Sertifikat',
                    v: drawerProgram.scheme === 'bnsp' ? 'BNSP + TUK DMI' : 'TUK DMI',
                  },
                  { k: 'Biaya', v: formatRupiah(drawerProgram.price) },
                ].map((spec) => (
                  <div key={spec.k} className="bg-[#EAE2D3]/70 dark:bg-[#172C4D] p-3">
                    <div className="font-mono text-[10px] uppercase tracking-wider text-[#637083] dark:text-[#8FA0B8]">
                      {spec.k}
                    </div>
                    <div className="font-semibold text-[#0E1F38] dark:text-[#F4EFE6] text-[13px] mt-0.5 tabular-nums">
                      {spec.v}
                    </div>
                  </div>
                ))}
              </div>

              <div>
                <h3 className="font-mono text-[11px] uppercase tracking-wider font-semibold text-[#637083] dark:text-[#8FA0B8] mb-1.5">
                  Ringkasan Capaian
                </h3>
                <p className="text-[#1D2D46] dark:text-[#EDE4D3] leading-relaxed">
                  {drawerProgram.outcome}
                </p>
              </div>

              <div>
                <h3 className="font-mono text-[11px] uppercase tracking-wider font-semibold text-[#637083] dark:text-[#8FA0B8] mb-1.5">
                  Peserta yang Disasar
                </h3>
                <p className="text-[#1D2D46] dark:text-[#EDE4D3] leading-relaxed">
                  {drawerProgram.audience}
                </p>
              </div>

              {drawerProgram.units.length > 0 ? (
                <div>
                  <div className="flex items-baseline justify-between mb-2">
                    <h3 className="font-mono text-[11px] uppercase tracking-wider font-semibold text-[#637083] dark:text-[#8FA0B8]">
                      Unit Kompetensi SKKNI
                    </h3>
                    <span className="font-mono text-[11px] text-[#637083] dark:text-[#8FA0B8]">
                      {drawerProgram.units.length} unit / {drawerProgram.unitGroup}
                    </span>
                  </div>
                  <div className="border border-[#DFD5C3] dark:border-[#1F365B] rounded-lg divide-y divide-[#DFD5C3] dark:divide-[#1F365B]">
                    {drawerProgram.units.map((u) => (
                      <div
                        key={u.code}
                        className="px-3.5 py-2.5 flex flex-col sm:flex-row sm:items-center justify-between gap-1.5 text-[12.5px]"
                      >
                        <div className="flex flex-col sm:flex-row sm:items-center gap-1 sm:gap-3">
                          <code className="font-mono text-[11.5px] text-[#B84310] dark:text-[#F5935A] shrink-0 font-semibold">
                            {u.code}
                          </code>
                          <span className="text-[#0E1F38] dark:text-[#F4EFE6]">{u.title}</span>
                        </div>
                        <span className="font-mono text-[10.5px] uppercase text-[#637083] dark:text-[#8FA0B8] shrink-0">
                          {u.type}
                        </span>
                      </div>
                    ))}
                  </div>
                </div>
              ) : (
                <div className="p-4 rounded-lg bg-[#EAE2D3]/70 dark:bg-[#172C4D] border border-[#DFD5C3] dark:border-[#1F365B]">
                  <h3 className="font-mono text-[11px] uppercase tracking-wider font-semibold text-[#637083] dark:text-[#8FA0B8] mb-1">
                    Status Sertifikasi · Non-BNSP
                  </h3>
                  <p className="text-[13px] text-[#3E4F69] dark:text-[#C7BFAF]">
                    Program ini adalah pelatihan teknis mandiri. Peserta menerima sertifikat penyelesaian pelatihan dari PT Dharma Masagi Indonesia.
                  </p>
                </div>
              )}

              <div>
                <h3 className="font-mono text-[11px] uppercase tracking-wider font-semibold text-[#637083] dark:text-[#8FA0B8] mb-2">
                  Kurikulum ({drawerProgram.curriculum.length} sesi)
                </h3>
                <div className="space-y-3">
                  {drawerProgram.curriculum.map((day) => (
                    <div
                      key={day.day}
                      className="p-3.5 rounded-lg border border-[#DFD5C3] dark:border-[#1F365B] bg-[#EAE2D3]/45 dark:bg-[#0C1A30]/70"
                    >
                      <h4 className="font-semibold text-[13px] text-[#0E1F38] dark:text-[#F4EFE6] mb-1.5">
                        {day.day}
                      </h4>
                      <ul className="list-disc pl-4 space-y-1 text-[12.5px] text-[#3E4F69] dark:text-[#C7BFAF]">
                        {day.items.map((item) => (
                          <li key={item}>{item}</li>
                        ))}
                      </ul>
                    </div>
                  ))}
                </div>
              </div>

              <div>
                <h3 className="font-mono text-[11px] uppercase tracking-wider font-semibold text-[#637083] dark:text-[#8FA0B8] mb-2">
                  Pilih Batch Pelaksanaan
                </h3>
                {drawerProgram.batches.length === 0 ? (
                  <p className="text-xs text-[#637083] dark:text-[#8FA0B8]">
                    Jadwal batch terbaru sedang disiapkan oleh admisi TUK.
                  </p>
                ) : (
                  <div role="radiogroup" aria-label="Pilihan batch" className="space-y-2">
                    {drawerProgram.batches.map((b, i) => (
                      <label
                        key={`${b.label}-${i}`}
                        className={`flex items-center justify-between gap-3 p-3.5 rounded-lg border cursor-pointer transition-colors ${
                          selectedBatchIdx === i
                            ? 'border-[#E05A1E] dark:border-[#F27435] bg-[#FBF0E6] dark:bg-[#F27435]/12'
                            : 'border-[#DFD5C3] dark:border-[#1F365B] hover:border-[#C9BDA7] dark:hover:border-[#2C4770]'
                        }`}
                      >
                        <div className="flex items-center gap-3">
                          <input
                            type="radio"
                            name="batchPick"
                            checked={selectedBatchIdx === i}
                            onChange={() => setSelectedBatchIdx(i)}
                            className="accent-[#E05A1E]"
                          />
                          <div>
                            <div className="font-semibold text-[13.5px] text-[#0E1F38] dark:text-[#F4EFE6]">
                              {b.label}
                            </div>
                            <div className="text-[12px] text-[#637083] dark:text-[#8FA0B8]">
                              {b.mode} &middot; {b.place}
                            </div>
                          </div>
                        </div>
                        <span className="font-mono text-[12px] font-semibold text-emerald-700 dark:text-emerald-400 tabular-nums shrink-0">
                          {b.seats} kursi
                        </span>
                      </label>
                    ))}
                  </div>
                )}
              </div>
            </div>

            <div className="shrink-0 px-6 py-4 border-t border-[#DFD5C3]/80 dark:border-[#243D66]/80 bg-[#EAE2D3]/65 dark:bg-[#0C1A30]/80 flex items-center justify-between gap-4">
              <div>
                <div className="text-lg font-bold text-[#0E1F38] dark:text-[#F4EFE6] tabular-nums">
                  {formatRupiah(drawerProgram.price)}
                </div>
                <div className="text-[11.5px] text-[#637083] dark:text-[#8FA0B8]">
                  {drawerProgram.scheme === 'bnsp'
                    ? 'Termasuk uji kompetensi BNSP'
                    : 'Termasuk sertifikat pelatihan'}
                </div>
              </div>
              <button
                type="button"
                data-testid="drawer-register-btn"
                onClick={() => openRegisterModal(drawerProgram, selectedBatchIdx)}
                className="h-11 px-5 rounded-lg bg-[#E05A1E] dark:bg-[#F27435] text-white dark:text-[#0A1628] text-sm font-semibold hover:bg-[#C94B14] dark:hover:bg-[#FF8A4F] transition-colors cursor-pointer"
              >
                Daftar Batch Ini
              </button>
            </div>
          </div>
        </div>
      )}

      {/* Registration Modal */}
      {regProgram && (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-[#0A1628]/55 dark:bg-[#050C18]/70 backdrop-blur-md"
          role="dialog"
          aria-modal="true"
          aria-labelledby="regModalTitle"
          onClick={(e) => {
            if (e.target === e.currentTarget) setRegProgram(null);
          }}
        >
          <div className="w-full max-w-[540px] max-h-[90vh] flex flex-col overflow-hidden bg-[#FDFBF7]/92 dark:bg-[#11223D]/90 backdrop-blur-xl backdrop-saturate-150 border border-white/60 dark:border-[#2C4770]/75 ring-1 ring-[#0E1F38]/8 dark:ring-white/10 rounded-2xl shadow-[0_24px_64px_rgba(10,22,40,0.28)] dark:shadow-[0_24px_64px_rgba(0,0,0,0.55)]">
            {regReceipt ? (
              <div className="p-6 sm:p-7 text-center overflow-y-auto flex-1">
                <div className="w-12 h-12 rounded-full bg-emerald-50 dark:bg-emerald-950/50 border border-emerald-200 dark:border-emerald-800 text-emerald-600 dark:text-emerald-400 flex items-center justify-center mx-auto mb-4">
                  <Check className="w-6 h-6" />
                </div>
                <h2
                  id="regModalTitle"
                  className="text-xl font-bold text-[#0E1F38] dark:text-[#F4EFE6] mb-1.5"
                >
                  Pendaftaran Tercatat
                </h2>
                <p className="text-sm text-[#3E4F69] dark:text-[#C7BFAF] mb-5">
                  Terima kasih, {regReceipt.name.split(' ')[0]}. Permintaan pendaftaran Anda masuk ke antrean admisi TUK-2121-067.
                </p>

                <div className="text-left space-y-3 mb-5">
                  <div className="p-3.5 rounded-xl bg-[#EAE2D3]/65 dark:bg-[#0C1A30] border border-[#DFD5C3] dark:border-[#1F365B]">
                    <div className="flex items-center justify-between text-[11px] font-mono uppercase tracking-wider text-[#637083] dark:text-[#8FA0B8] mb-1">
                      <span>Nomor Registrasi</span>
                      <button
                        type="button"
                        onClick={() => copyRefCode(regReceipt.regCode)}
                        className="inline-flex items-center gap-1 text-[#B84310] dark:text-[#F5935A] font-semibold cursor-pointer"
                      >
                        <Copy className="w-3 h-3" />
                        {copiedRef ? 'Tersalin' : 'Salin'}
                      </button>
                    </div>
                    <div
                      data-testid="registration-receipt-code"
                      className="font-mono text-base font-bold text-[#0E1F38] dark:text-[#F5935A]"
                    >
                      {regReceipt.regCode}
                    </div>
                  </div>

                  <div className="p-3.5 rounded-xl bg-[#EAE2D3]/65 dark:bg-[#0C1A30] border border-[#DFD5C3] dark:border-[#1F365B]">
                    <div className="text-[11px] font-mono uppercase tracking-wider text-[#637083] dark:text-[#8FA0B8] mb-1">
                      Program &amp; Batch
                    </div>
                    <div className="font-semibold text-sm text-[#0E1F38] dark:text-[#F4EFE6]">
                      {regReceipt.programTitle}
                    </div>
                    <div className="text-xs text-[#637083] dark:text-[#8FA0B8] mt-0.5">
                      {regReceipt.batchLabel} &middot; {regReceipt.batchPlace}
                    </div>
                  </div>

                  <div className="p-3.5 rounded-xl bg-[#EAE2D3]/65 dark:bg-[#0C1A30] border border-[#DFD5C3] dark:border-[#1F365B] flex items-center justify-between">
                    <div>
                      <div className="text-[11px] font-mono uppercase tracking-wider text-[#637083] dark:text-[#8FA0B8]">
                        Total Biaya
                      </div>
                      <div className="font-bold text-sm text-[#0E1F38] dark:text-[#F4EFE6] tabular-nums">
                        {formatRupiah(regReceipt.totalPrice)}
                      </div>
                    </div>
                    <span className="text-xs text-[#637083] dark:text-[#8FA0B8]">
                      {regReceipt.affiliation}
                    </span>
                  </div>
                </div>

                <p className="inline-flex items-center justify-center gap-1.5 text-xs text-[#637083] dark:text-[#8FA0B8] mb-5">
                  <Lock className="w-3.5 h-3.5" />
                  Nomor registrasi bersifat tetap dan tidak dapat diubah setelah diterbitkan.
                </p>

                <button
                  type="button"
                  onClick={() => setRegProgram(null)}
                  className="w-full h-11 rounded-lg bg-[#0E1F38] dark:bg-[#EDE4D3] text-[#FDFBF7] dark:text-[#0A1628] text-sm font-semibold hover:opacity-90 cursor-pointer"
                >
                  Selesai
                </button>
              </div>
            ) : (
              <>
                <div className="shrink-0 px-6 py-4 border-b border-[#DFD5C3]/80 dark:border-[#243D66]/80 flex items-start justify-between gap-4">
                  <div>
                    <h2 id="regModalTitle" className="text-lg font-bold text-[#0E1F38] dark:text-[#F4EFE6]">
                      Formulir Pendaftaran
                    </h2>
                    <p className="text-xs text-[#637083] dark:text-[#8FA0B8]">
                      {regProgram.title} / {regProgram.schemeLabel}
                    </p>
                  </div>
                  <button
                    type="button"
                    onClick={() => setRegProgram(null)}
                    aria-label="Tutup formulir pendaftaran"
                    className="w-9 h-9 rounded-lg border border-[#DFD5C3] dark:border-[#2C4770] flex items-center justify-center text-[#637083] dark:text-[#8FA0B8] hover:text-[#0E1F38] dark:hover:text-[#F4EFE6] cursor-pointer"
                  >
                    <X className="w-4 h-4" />
                  </button>
                </div>

                <form onSubmit={handleRegisterSubmit} noValidate className="p-6 space-y-4 overflow-y-auto flex-1">
                  {regProgram.batches.length > 0 && (
                    <div>
                      <label htmlFor="fBatch" className="block text-xs font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1">
                        Batch <span className="text-red-600">*</span>
                      </label>
                      <select
                        id="fBatch"
                        value={regBatchIdx}
                        onChange={(e) => setRegBatchIdx(Number(e.target.value))}
                        className="w-full h-11 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-sm text-[#0E1F38] dark:text-[#F4EFE6]"
                      >
                        {regProgram.batches.map((b, i) => (
                          <option key={`${b.label}-${i}`} value={i}>
                            {b.label} · {b.place} ({b.seats} kursi)
                          </option>
                        ))}
                      </select>
                    </div>
                  )}

                  <div>
                    <label htmlFor="fName" className="block text-xs font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1">
                      Nama lengkap <span className="text-red-600">*</span>
                    </label>
                    <input
                      id="fName"
                      type="text"
                      value={regName}
                      onChange={(e) => setRegName(e.target.value)}
                      placeholder="Sesuai kartu identitas"
                      className="w-full h-11 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-sm text-[#0E1F38] dark:text-[#F4EFE6] placeholder:text-[#637083] dark:placeholder:text-[#8FA0B8]"
                    />
                    {regErrors.name && (
                      <p data-testid="reg-error-name" className="mt-1 text-xs text-red-600 dark:text-red-400">
                        {regErrors.name}
                      </p>
                    )}
                  </div>

                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div>
                      <label htmlFor="fEmail" className="block text-xs font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1">
                        Email <span className="text-red-600">*</span>
                      </label>
                      <input
                        id="fEmail"
                        type="email"
                        value={regEmail}
                        onChange={(e) => setRegEmail(e.target.value)}
                        placeholder="nama@email.com"
                        className="w-full h-11 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-sm text-[#0E1F38] dark:text-[#F4EFE6] placeholder:text-[#637083] dark:placeholder:text-[#8FA0B8]"
                      />
                      {regErrors.email && (
                        <p data-testid="reg-error-email" className="mt-1 text-xs text-red-600 dark:text-red-400">
                          {regErrors.email}
                        </p>
                      )}
                    </div>
                    <div>
                      <label htmlFor="fPhone" className="block text-xs font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1">
                        Nomor WhatsApp <span className="text-red-600">*</span>
                      </label>
                      <input
                        id="fPhone"
                        type="tel"
                        value={regPhone}
                        onChange={(e) => setRegPhone(e.target.value)}
                        placeholder="08xxxxxxxxxx"
                        className="w-full h-11 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-sm text-[#0E1F38] dark:text-[#F4EFE6] placeholder:text-[#637083] dark:placeholder:text-[#8FA0B8]"
                      />
                      {regErrors.phone && (
                        <p data-testid="reg-error-phone" className="mt-1 text-xs text-red-600 dark:text-red-400">
                          {regErrors.phone}
                        </p>
                      )}
                    </div>
                  </div>

                  <div>
                    <label htmlFor="fAffil" className="block text-xs font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1">
                      Afiliasi
                    </label>
                    <select
                      id="fAffil"
                      value={regAffiliation}
                      onChange={(e) => setRegAffiliation(e.target.value as AffiliationType)}
                      className="w-full h-11 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-sm text-[#0E1F38] dark:text-[#F4EFE6]"
                    >
                      <option value="Pelajar/Mahasiswa">Pelajar / Mahasiswa</option>
                      <option value="Umum">Umum</option>
                      <option value="Perusahaan">Perusahaan</option>
                    </select>
                  </div>

                  {/* Cost breakdown */}
                  <div className="p-3.5 rounded-lg bg-[#EAE2D3]/65 dark:bg-[#0C1A30] border border-[#DFD5C3] dark:border-[#1F365B] text-[13px] space-y-1.5 tabular-nums">
                    {regProgram.scheme === 'bnsp' ? (
                      <>
                        <div className="flex justify-between text-[#3E4F69] dark:text-[#C7BFAF]">
                          <span>Biaya uji kompetensi</span>
                          <span>{formatRupiah(regProgram.feeUji)}</span>
                        </div>
                        <div className="flex justify-between text-[#3E4F69] dark:text-[#C7BFAF]">
                          <span>Biaya pelatihan</span>
                          <span>{formatRupiah(regProgram.feeLatih)}</span>
                        </div>
                      </>
                    ) : (
                      <>
                        <div className="flex justify-between text-[#3E4F69] dark:text-[#C7BFAF]">
                          <span>Biaya pelatihan</span>
                          <span>{formatRupiah(regProgram.feeLatih)}</span>
                        </div>
                        <div className="flex justify-between text-[#3E4F69] dark:text-[#C7BFAF]">
                          <span>Biaya uji kompetensi</span>
                          <span>Tidak termasuk</span>
                        </div>
                      </>
                    )}
                    <div className="flex justify-between font-bold text-[#0E1F38] dark:text-[#F4EFE6] pt-1.5 border-t border-[#DFD5C3] dark:border-[#1F365B]">
                      <span>Total</span>
                      <span>{formatRupiah(regProgram.price)}</span>
                    </div>
                  </div>

                  <div>
                    <label className="flex items-start gap-2.5 text-xs text-[#3E4F69] dark:text-[#C7BFAF] cursor-pointer">
                      <input
                        id="fAgree"
                        type="checkbox"
                        checked={regAgree}
                        onChange={(e) => setRegAgree(e.target.checked)}
                        className="mt-0.5 accent-[#E05A1E]"
                      />
                      <span>
                        Saya menyetujui data di atas digunakan untuk proses pendaftaran dan komunikasi terkait program ini.
                      </span>
                    </label>
                    {regErrors.agree && (
                      <p data-testid="reg-error-agree" className="mt-1 text-xs text-red-600 dark:text-red-400">
                        {regErrors.agree}
                      </p>
                    )}
                  </div>

                  {regSubmitErr && (
                    <div className="p-3 rounded-lg bg-red-50 dark:bg-red-950/40 border border-red-200 dark:border-red-800 text-xs text-red-700 dark:text-red-300">
                      {regSubmitErr}
                    </div>
                  )}

                  <div className="flex items-center justify-end gap-2.5 pt-2 border-t border-[#DFD5C3] dark:border-[#1F365B]">
                    <button
                      type="button"
                      onClick={() => setRegProgram(null)}
                      className="h-10 px-4 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] text-sm font-medium text-[#3E4F69] dark:text-[#C7BFAF] hover:text-[#0E1F38] dark:hover:text-[#F4EFE6] cursor-pointer"
                    >
                      Batal
                    </button>
                    <button
                      type="submit"
                      disabled={regSubmitting}
                      data-testid="reg-submit-btn"
                      className="h-10 px-5 rounded-lg bg-[#E05A1E] dark:bg-[#F27435] text-white dark:text-[#0A1628] text-sm font-semibold hover:bg-[#C94B14] dark:hover:bg-[#FF8A4F] disabled:opacity-60 transition-colors cursor-pointer"
                    >
                      {regSubmitting ? 'Menyimpan...' : 'Kirim Pendaftaran'}
                    </button>
                  </div>
                </form>
              </>
            )}
          </div>
        </div>
      )}
    </section>
  );
};
