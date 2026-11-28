import React, { useState } from 'react';
import {
  ArrowRight,
  Award,
  Briefcase,
  Check,
  Cpu,
  ExternalLink,
  Instagram,
  Mail,
  MapPin,
  MessageCircle,
  Monitor,
  Send,
  ShieldCheck,
} from 'lucide-react';
import { DMI_FOOTER_LOGO } from '../data/brandAssets';
import {
  ASSESSOR_TEAM,
  INSTITUTION_INFO,
  PARTNER_INSTITUTIONS,
  SERVICE_PILLARS,
} from '../data/seedData';
import { validateInquiryInput } from '../utils/crypto';

interface HeroSectionProps {
  bnspCount: number;
  mandiriCount: number;
  onOpenVerify: () => void;
}

export const HeroSection: React.FC<HeroSectionProps> = ({
  bnspCount,
  mandiriCount,
  onOpenVerify,
}) => {
  return (
    <section
      id="tentang"
      className="relative scroll-mt-20 pt-12 pb-14 lg:pt-16 lg:pb-16 border-b border-[#DFD5C3] dark:border-[#1F365B] hero-architectural-grid"
    >
      {/* Soft top-to-bottom fade over grid so content stays crisp */}
      <div
        aria-hidden="true"
        className="pointer-events-none absolute inset-0 bg-gradient-to-b from-[#F5F0E6]/40 via-[#F5F0E6]/80 to-[#F5F0E6] dark:from-[#0A1628]/45 dark:via-[#0A1628]/80 dark:to-[#0A1628]"
      />

      <div className="relative max-w-[1160px] mx-auto px-5">
        <div className="grid grid-cols-1 lg:grid-cols-[minmax(0,1.2fr)_minmax(0,0.8fr)] gap-10 lg:gap-12 items-stretch pb-12 border-b border-[#DFD5C3] dark:border-[#1F365B]">
          {/* Left column */}
          <div className="flex flex-col justify-between">
            <div>
            <p className="font-mono text-[11px] tracking-[0.08em] uppercase text-[#B84310] dark:text-[#F5935A] font-semibold mb-4">
              {INSTITUTION_INFO.tukCode} &middot; {INSTITUTION_INFO.parentLsp} &middot;{' '}
              {INSTITUTION_INFO.tagline}
            </p>
            <h1 className="text-[32px] sm:text-[42px] lg:text-[46px] font-bold leading-[1.12] tracking-[-0.03em] text-[#0E1F38] dark:text-[#F4EFE6] max-w-[20ch] mb-5">
              Lembaga Pelatihan Kerja dan Tempat Uji Kompetensi BNSP.
            </h1>
            <p className="text-[15.5px] leading-[1.68] text-[#3E4F69] dark:text-[#C7BFAF] max-w-[58ch] mb-7">
              {INSTITUTION_INFO.companyName} bergerak di bidang pelatihan vokasi, sertifikasi kompetensi BNSP berbasis SKKNI, dan penyediaan infrastruktur Computer Based Test (CBT). Didirikan pada tahun 2024 untuk memfasilitasi peningkatan kualifikasi dan pengakuan keahlian secara transparan, akurat, dan objektif.
            </p>

            <div className="flex flex-wrap items-center gap-3 mb-9">
              <a
                href="#katalog"
                className="inline-flex items-center gap-2 h-11 px-5 rounded-lg bg-[#E05A1E] dark:bg-[#F27435] text-white dark:text-[#0A1628] text-sm font-semibold hover:bg-[#C94B14] dark:hover:bg-[#FF8A4F] transition-colors shadow-sm"
              >
                <span>Jelajahi Skema &amp; Daftar</span>
                <ArrowRight className="w-4 h-4" />
              </a>
              <button
                type="button"
                onClick={onOpenVerify}
                data-testid="hero-verify-btn"
                className="inline-flex items-center gap-2 h-11 px-4 rounded-lg bg-[#FDFBF7] dark:bg-[#11223D] border border-[#C9BDA7] dark:border-[#2C4770] text-[#0E1F38] dark:text-[#F4EFE6] text-sm font-medium hover:bg-[#EAE2D3] dark:hover:bg-[#172C4D] transition-colors cursor-pointer"
              >
                <ShieldCheck className="w-4 h-4 text-[#B84310] dark:text-[#F5935A]" />
                <span>Verifikasi Sertifikat</span>
              </button>
            </div>
            </div>

            {/* 4-column institutional fact strip with strong tabular metric figures */}
            <dl className="grid grid-cols-2 sm:grid-cols-4 gap-px bg-[#DFD5C3] dark:bg-[#1F365B] border border-[#DFD5C3] dark:border-[#1F365B] rounded-xl overflow-hidden shadow-[0_1px_2px_rgba(14,31,56,0.04)]">
              <div className="bg-[#FDFBF7] dark:bg-[#11223D] p-4">
                <dt className="text-[11px] font-medium text-[#637083] dark:text-[#8FA0B8] mb-1">
                  Skema BNSP
                </dt>
                <dd className="flex items-baseline gap-1.5 text-[#0E1F38] dark:text-[#F4EFE6] tabular-nums">
                  <span className="text-[22px] font-bold tracking-tight leading-none">{bnspCount}</span>
                  <span className="text-[12px] font-medium text-[#3E4F69] dark:text-[#C7BFAF]">SKKNI</span>
                </dd>
              </div>
              <div className="bg-[#FDFBF7] dark:bg-[#11223D] p-4">
                <dt className="text-[11px] font-medium text-[#637083] dark:text-[#8FA0B8] mb-1">
                  Pelatihan Mandiri
                </dt>
                <dd className="flex items-baseline gap-1.5 text-[#0E1F38] dark:text-[#F4EFE6] tabular-nums">
                  <span className="text-[22px] font-bold tracking-tight leading-none">{mandiriCount}</span>
                  <span className="text-[12px] font-medium text-[#3E4F69] dark:text-[#C7BFAF]">program</span>
                </dd>
              </div>
              <div className="bg-[#FDFBF7] dark:bg-[#11223D] p-4">
                <dt className="text-[11px] font-medium text-[#637083] dark:text-[#8FA0B8] mb-1">
                  Mitra Institusi
                </dt>
                <dd className="flex items-baseline gap-1.5 text-[#0E1F38] dark:text-[#F4EFE6] tabular-nums">
                  <span className="text-[22px] font-bold tracking-tight leading-none">
                    {PARTNER_INSTITUTIONS.length}
                  </span>
                  <span className="text-[12px] font-medium text-[#3E4F69] dark:text-[#C7BFAF]">institusi</span>
                </dd>
              </div>
              <div className="bg-[#FDFBF7] dark:bg-[#11223D] p-4">
                <dt className="text-[11px] font-medium text-[#637083] dark:text-[#8FA0B8] mb-1">
                  Personel Tersertifikasi
                </dt>
                <dd className="flex items-baseline gap-1.5 text-[#0E1F38] dark:text-[#F4EFE6] tabular-nums">
                  <span className="text-[22px] font-bold tracking-tight leading-none">
                    {ASSESSOR_TEAM.length}
                  </span>
                  <span className="text-[12px] font-medium text-[#3E4F69] dark:text-[#C7BFAF]">asesor</span>
                </dd>
              </div>
            </dl>
          </div>

          {/* Right column: Identitas Lembaga card */}
          <aside
            aria-label="Identitas dan legalitas lembaga"
            className="flex flex-col bg-[#FDFBF7] dark:bg-[#11223D] border border-[#DFD5C3] dark:border-[#1F365B] rounded-xl overflow-hidden shadow-[0_6px_24px_rgba(14,31,56,0.06)] dark:shadow-[0_10px_28px_rgba(0,0,0,0.28)]"
          >
            <div className="px-5 py-4 bg-[#0E1F38] dark:bg-[#172C4D] border-b border-[#1F365B] flex items-center justify-between gap-3">
              <h2 className="text-[15px] font-semibold text-[#F4EFE6]">
                Identitas Lembaga
              </h2>
              <span className="inline-flex items-center gap-1.5 text-[11px] font-mono font-semibold uppercase tracking-wide text-[#F5935A]">
                <ShieldCheck className="w-3.5 h-3.5" />
                Terdaftar BNSP
              </span>
            </div>

            <dl className="flex-1 flex flex-col justify-center divide-y divide-[#DFD5C3] dark:divide-[#1F365B] px-5 text-[13px]">
              <div className="py-3 flex justify-between gap-4">
                <dt className="text-[#637083] dark:text-[#8FA0B8] shrink-0">Lisensi Induk</dt>
                <dd className="text-right text-[#0E1F38] dark:text-[#F4EFE6] font-medium">
                  <code className="font-mono text-[12px] text-[#B84310] dark:text-[#F5935A] font-semibold">
                    {INSTITUTION_INFO.bnspLicense}
                  </code>{' '}
                  &middot; {INSTITUTION_INFO.parentLsp}
                </dd>
              </div>
              <div className="py-3 flex justify-between gap-4">
                <dt className="text-[#637083] dark:text-[#8FA0B8] shrink-0">Kemitraan</dt>
                <dd className="text-right text-[#0E1F38] dark:text-[#F4EFE6] font-medium">
                  {INSTITUTION_INFO.partnerLsp}
                </dd>
              </div>
              <div className="py-3 flex justify-between gap-4">
                <dt className="text-[#637083] dark:text-[#8FA0B8] shrink-0">Kode TUK</dt>
                <dd className="text-right font-mono text-[12.5px] font-semibold text-[#0E1F38] dark:text-[#F4EFE6]">
                  {INSTITUTION_INFO.tukCode}
                </dd>
              </div>
              <div className="py-3 flex justify-between gap-4">
                <dt className="text-[#637083] dark:text-[#8FA0B8] shrink-0">Tahun Berdiri</dt>
                <dd className="text-right text-[#0E1F38] dark:text-[#F4EFE6] font-medium">
                  {INSTITUTION_INFO.foundedYear} &middot; {INSTITUTION_INFO.city}
                </dd>
              </div>
              <div className="py-3 flex justify-between gap-4">
                <dt className="text-[#637083] dark:text-[#8FA0B8] shrink-0">Pimpinan</dt>
                <dd className="text-right text-[#0E1F38] dark:text-[#F4EFE6] font-medium">
                  {INSTITUTION_INFO.leader}
                </dd>
              </div>
            </dl>

            <div className="px-5 py-4 bg-[#EAE2D3]/75 dark:bg-[#0C1A30]/80 border-t border-[#DFD5C3] dark:border-[#1F365B] space-y-2.5">
              <p className="text-[12.5px] leading-relaxed text-[#3E4F69] dark:text-[#C7BFAF]">
                Kantor administrasi Jatiasih, laboratorium uji Bantargebang, Kota Bekasi.
              </p>
              <div className="flex flex-wrap gap-4 text-[12.5px] font-semibold">
                <a
                  href="#kontak"
                  className="text-[#B84310] dark:text-[#F5935A] hover:underline underline-offset-4"
                >
                  Hubungi admisi
                </a>
                <a
                  href="#mitra"
                  className="text-[#B84310] dark:text-[#F5935A] hover:underline underline-offset-4"
                >
                  Lihat 14 institusi mitra
                </a>
              </div>
            </div>
          </aside>
        </div>

        {/* Visi & Misi Band */}
        <div className="pt-10">
          <div className="flex flex-wrap items-baseline justify-between gap-3 mb-4">
            <h2 className="text-[17px] font-semibold tracking-tight text-[#0E1F38] dark:text-[#F4EFE6]">
              Visi &amp; Misi Perusahaan
            </h2>
            <span className="font-mono text-[11px] uppercase tracking-[0.06em] text-[#637083] dark:text-[#8FA0B8]">
              Profil institusi &middot; {INSTITUTION_INFO.tukCode}
            </span>
          </div>

          <div className="grid grid-cols-1 lg:grid-cols-[minmax(0,0.92fr)_minmax(0,1.08fr)] gap-px bg-[#DFD5C3] dark:bg-[#1F365B] border border-[#DFD5C3] dark:border-[#1F365B] rounded-xl overflow-hidden shadow-[0_1px_2px_rgba(14,31,56,0.04)]">
            <div className="bg-[#FDFBF7] dark:bg-[#11223D] p-6">
              <h3 className="text-[11px] font-mono uppercase tracking-[0.12em] font-semibold text-[#B84310] dark:text-[#F5935A] mb-3">
                Visi
              </h3>
              <p className="text-[14px] leading-[1.72] text-[#1D2D46] dark:text-[#EDE4D3] max-w-[54ch]">
                Menjadi mitra terpercaya dalam mengukur dan mengakui keahlian individu serta memberikan layanan uji kompetensi yang berkualitas tinggi untuk mendukung perkembangan profesional dan pertumbuhan industri.
              </p>
            </div>
            <div className="bg-[#FDFBF7] dark:bg-[#11223D] p-6">
              <h3 className="text-[11px] font-mono uppercase tracking-[0.12em] font-semibold text-[#B84310] dark:text-[#F5935A] mb-3">
                Misi
              </h3>
              <ol className="space-y-3">
                {[
                  'Memberikan layanan pelatihan dan uji kompetensi yang adil, akurat, dan andal bagi individu dan organisasi.',
                  'Memfasilitasi peningkatan kualifikasi dan keterampilan melalui sertifikasi kompetensi BNSP.',
                  'Mendukung pertumbuhan industri dengan memastikan tenaga kerja yang berkualitas tinggi.',
                ].map((item, idx) => (
                  <li
                    key={item}
                    className="flex items-start gap-3 text-[13.5px] leading-[1.65] text-[#1D2D46] dark:text-[#EDE4D3]"
                  >
                    <span className="font-mono text-[11px] font-semibold text-[#B84310] dark:text-[#F5935A] bg-[#FBF0E6] dark:bg-[#F27435]/12 border border-[#ECC3A8] dark:border-[#F27435]/35 rounded px-1.5 py-0.5 shrink-0 mt-0.5 tabular-nums">
                      0{idx + 1}
                    </span>
                    <span>{item}</span>
                  </li>
                ))}
              </ol>
            </div>
          </div>
        </div>
      </div>
    </section>
  );
};

function PillarIcon({ icon }: { icon: string }) {
  switch (icon) {
    case 'monitor':
      return <Monitor className="w-[18px] h-[18px]" />;
    case 'briefcase':
      return <Briefcase className="w-[18px] h-[18px]" />;
    case 'award':
      return <Award className="w-[18px] h-[18px]" />;
    default:
      return <Cpu className="w-[18px] h-[18px]" />;
  }
}

export const ServicesSection: React.FC = () => {
  return (
    <section
      id="layanan"
      className="scroll-mt-20 py-14 lg:py-16 border-b border-[#DFD5C3] dark:border-[#1F365B]"
    >
      <div className="max-w-[1160px] mx-auto px-5">
        <div className="flex flex-col md:flex-row md:items-end justify-between gap-4 pb-6 mb-8 border-b border-[#DFD5C3] dark:border-[#1F365B]">
          <div className="max-w-[660px]">
            <span className="block font-mono text-[11px] uppercase tracking-[0.08em] text-[#B84310] dark:text-[#F5935A] font-semibold mb-2">
              01 &middot; Layanan Lembaga
            </span>
            <h2 className="text-[24px] sm:text-[30px] font-bold tracking-[-0.025em] leading-[1.18] text-[#0E1F38] dark:text-[#F4EFE6] mb-2">
              Empat pilar layanan pelatihan, sertifikasi, dan infrastruktur ujian
            </h2>
            <p className="text-[14px] leading-relaxed text-[#3E4F69] dark:text-[#C7BFAF]">
              Layanan disusun mengikuti kebutuhan industri: peningkatan keterampilan teknis, penguatan manajemen, pengakuan kompetensi resmi, dan penyediaan sarana ujian berbasis komputer.
            </p>
          </div>
          <div className="text-left md:text-right shrink-0">
            <span className="block text-[11px] font-mono uppercase tracking-wider text-[#637083] dark:text-[#8FA0B8]">
              Pilar Layanan
            </span>
            <span className="text-[15px] font-semibold text-[#0E1F38] dark:text-[#F4EFE6] tabular-nums">
              4 bidang utama
            </span>
          </div>
        </div>

        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          {SERVICE_PILLARS.map((pillar) => {
            const isLead = 'lead' in pillar && pillar.lead;
            return (
              <article
                key={pillar.no}
                className={`flex flex-col bg-[#FDFBF7] dark:bg-[#11223D] border rounded-xl p-6 shadow-[0_1px_2px_rgba(14,31,56,0.04)] hover:-translate-y-0.5 hover:shadow-md transition-all ${
                  isLead
                    ? 'border-[#E05A1E]/45 dark:border-[#F27435]/45'
                    : 'border-[#DFD5C3] dark:border-[#1F365B] hover:border-[#C9BDA7] dark:hover:border-[#2C4770]'
                }`}
              >
                <div className="flex items-center justify-between mb-4">
                  <span
                    className={`w-9 h-9 rounded-lg border flex items-center justify-center ${
                      isLead
                        ? 'bg-[#FBF0E6] dark:bg-[#F27435]/12 border-[#ECC3A8] dark:border-[#F27435]/40 text-[#B84310] dark:text-[#F5935A]'
                        : 'bg-[#EAE2D3] dark:bg-[#172C4D] border-[#DFD5C3] dark:border-[#2C4770] text-[#0E1F38] dark:text-[#F4EFE6]'
                    }`}
                  >
                    <PillarIcon icon={pillar.icon} />
                  </span>
                  <span className="font-mono text-[11px] text-[#637083] dark:text-[#8FA0B8] tabular-nums">
                    {isLead ? (
                      <>
                        <span className="text-[#B84310] dark:text-[#F5935A] font-semibold">
                          Layanan Utama
                        </span>{' '}
                        &middot; {pillar.no}
                      </>
                    ) : (
                      pillar.no
                    )}
                  </span>
                </div>
                <h3 className="text-[16.5px] font-semibold tracking-tight text-[#0E1F38] dark:text-[#F4EFE6] mb-2">
                  {pillar.title}
                </h3>
                <p className="text-[13.5px] leading-[1.64] text-[#3E4F69] dark:text-[#C7BFAF] mb-5">
                  {pillar.description}
                </p>
                <div className="mt-auto pt-3.5 border-t border-[#DFD5C3] dark:border-[#1F365B] font-mono text-[10.5px] uppercase tracking-[0.08em] font-semibold text-[#B84310] dark:text-[#F5935A]">
                  {pillar.tag}
                </div>
              </article>
            );
          })}
        </div>
      </div>
    </section>
  );
};

export const PartnersSection: React.FC = () => {
  const [failedLogos, setFailedLogos] = useState<Record<string, boolean>>({});
  const [loadedLogos, setLoadedLogos] = useState<Record<string, boolean>>({});

  return (
    <section
      id="mitra"
      className="scroll-mt-20 py-14 lg:py-16 border-b border-[#DFD5C3] dark:border-[#1F365B]"
    >
      <div className="max-w-[1160px] mx-auto px-5">
        <div className="flex flex-col md:flex-row md:items-end justify-between gap-4 pb-6 mb-8 border-b border-[#DFD5C3] dark:border-[#1F365B]">
          <div className="max-w-[660px]">
            <span className="block font-mono text-[11px] uppercase tracking-[0.08em] text-[#B84310] dark:text-[#F5935A] font-semibold mb-2">
              04 &middot; Kemitraan Institusi
            </span>
            <h2 className="text-[24px] sm:text-[30px] font-bold tracking-[-0.025em] leading-[1.18] text-[#0E1F38] dark:text-[#F4EFE6] mb-2">
              Sekolah Menengah Kejuruan, Perguruan Tinggi, dan Badan Nasional Mitra
            </h2>
            <p className="text-[14px] leading-relaxed text-[#3E4F69] dark:text-[#C7BFAF]">
              Kolaborasi penyelenggaraan uji kompetensi keahlian dan pengembangan infrastruktur aplikasi ujian berbasis komputer (CBT).
            </p>
          </div>
          <div className="text-left md:text-right shrink-0">
            <span className="block text-[11px] font-mono uppercase tracking-wider text-[#637083] dark:text-[#8FA0B8]">
              Total Mitra
            </span>
            <span className="text-[15px] font-semibold text-[#0E1F38] dark:text-[#F4EFE6] tabular-nums">
              {PARTNER_INSTITUTIONS.length} institusi
            </span>
          </div>
        </div>

        <div className="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-3.5">
          {PARTNER_INSTITUTIONS.map((partner) => {
            const isLoaded = Boolean(loadedLogos[partner.id]);
            const isFailed = Boolean(failedLogos[partner.id]);
            return (
              <article
                key={partner.id}
                className="flex flex-col bg-[#FDFBF7] dark:bg-[#11223D] border border-[#DFD5C3] dark:border-[#1F365B] hover:border-[#C9BDA7] dark:hover:border-[#2C4770] rounded-xl p-4 shadow-[0_1px_2px_rgba(14,31,56,0.03)] hover:-translate-y-0.5 hover:shadow-md transition-all"
              >
                {/* Single clean studio logo mat with instant monogram fallback until image decodes */}
                <div className="relative h-[80px] flex items-center justify-center bg-white dark:bg-[#FAF7F0] border border-[#DFD5C3]/80 dark:border-[#2C4770] rounded-lg px-4 py-3 mb-3.5 overflow-hidden">
                  {(!isLoaded || isFailed) && (
                    <span
                      aria-hidden={!isFailed}
                      className="font-mono text-[12px] font-semibold tracking-[0.12em] uppercase text-[#637083]"
                    >
                      {partner.shortCode}
                    </span>
                  )}
                  {!isFailed && (
                    <img
                      src={partner.logoUrl}
                      alt={`Logo ${partner.name}`}
                      decoding="async"
                      referrerPolicy="no-referrer"
                      onLoad={() =>
                        setLoadedLogos((prev) => ({ ...prev, [partner.id]: true }))
                      }
                      onError={() =>
                        setFailedLogos((prev) => ({ ...prev, [partner.id]: true }))
                      }
                      className={`max-h-[54px] max-w-full w-auto h-auto object-contain transition-opacity duration-200 ${
                        isLoaded ? 'opacity-100' : 'opacity-0 absolute'
                      }`}
                    />
                  )}
                </div>
                <h3 className="text-[13px] font-semibold leading-snug text-[#0E1F38] dark:text-[#F4EFE6] mb-3 min-h-[2.7em]">
                  {partner.name}
                </h3>
                <div className="mt-auto pt-2.5 border-t border-[#DFD5C3] dark:border-[#1F365B] flex items-center justify-between gap-2 text-[10.5px] font-mono text-[#637083] dark:text-[#8FA0B8]">
                  <span className="truncate">{partner.kind}</span>
                  <span className="shrink-0 tabular-nums">{partner.no}</span>
                </div>
              </article>
            );
          })}
        </div>
      </div>
    </section>
  );
};

export const AssessorsSection: React.FC = () => {
  const [copiedId, setCopiedId] = useState<string | null>(null);
  const [failedPhotos, setFailedPhotos] = useState<Record<string, boolean>>({});
  const [loadedPhotos, setLoadedPhotos] = useState<Record<string, boolean>>({});

  const copyEmail = async (id: string, email: string) => {
    try {
      await navigator.clipboard.writeText(email);
    } catch {
      const ta = document.createElement('textarea');
      ta.value = email;
      ta.style.position = 'fixed';
      ta.style.opacity = '0';
      document.body.appendChild(ta);
      ta.select();
      document.execCommand('copy');
      document.body.removeChild(ta);
    }
    setCopiedId(id);
    window.setTimeout(() => setCopiedId((cur) => (cur === id ? null : cur)), 2000);
  };

  return (
    <section
      id="asesor"
      className="scroll-mt-20 py-14 lg:py-16 border-b border-[#DFD5C3] dark:border-[#1F365B]"
    >
      <div className="max-w-[1160px] mx-auto px-5">
        <div className="flex flex-col md:flex-row md:items-end justify-between gap-4 pb-6 mb-8 border-b border-[#DFD5C3] dark:border-[#1F365B]">
          <div className="max-w-[660px]">
            <span className="block font-mono text-[11px] uppercase tracking-[0.08em] text-[#B84310] dark:text-[#F5935A] font-semibold mb-2">
              05 &middot; Personel Tersertifikasi
            </span>
            <h2 className="text-[24px] sm:text-[30px] font-bold tracking-[-0.025em] leading-[1.18] text-[#0E1F38] dark:text-[#F4EFE6] mb-2">
              Data Asesor &amp; Trainer Sektor LSP
            </h2>
            <p className="text-[14px] leading-relaxed text-[#3E4F69] dark:text-[#C7BFAF]">
              Personel bersertifikat yang mendukung pelatihan, pendampingan, dan penilaian kompetensi di lingkungan LSP.
            </p>
          </div>
          <div className="text-left md:text-right shrink-0">
            <span className="block text-[11px] font-mono uppercase tracking-wider text-[#637083] dark:text-[#8FA0B8]">
              Total Personel
            </span>
            <span className="text-[15px] font-semibold text-[#0E1F38] dark:text-[#F4EFE6] tabular-nums">
              {ASSESSOR_TEAM.length} orang
            </span>
          </div>
        </div>

        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-5">
          {ASSESSOR_TEAM.map((person) => {
            const isCopied = copiedId === person.id;
            const isLoaded = Boolean(loadedPhotos[person.id]);
            const isFailed = Boolean(failedPhotos[person.id]);
            return (
              <article
                key={person.id}
                className="flex flex-col bg-[#FDFBF7] dark:bg-[#11223D] border border-[#DFD5C3] dark:border-[#1F365B] hover:border-[#C9BDA7] dark:hover:border-[#2C4770] rounded-xl overflow-hidden shadow-[0_1px_2px_rgba(14,31,56,0.04)] hover:-translate-y-0.5 hover:shadow-md transition-all"
              >
                <div className="relative aspect-[4/3] bg-[#EAE2D3] dark:bg-[#172C4D] border-b border-[#DFD5C3] dark:border-[#1F365B] overflow-hidden flex items-center justify-center">
                  <span
                    aria-hidden="true"
                    className="font-mono text-2xl font-semibold tracking-widest text-[#637083] dark:text-[#8FA0B8]"
                  >
                    {person.initials}
                  </span>
                  {!isFailed && (
                    <img
                      src={person.photoUrl}
                      alt={`Foto ${person.name}`}
                      decoding="async"
                      referrerPolicy="no-referrer"
                      style={{ objectPosition: person.focalPosition }}
                      onLoad={() =>
                        setLoadedPhotos((prev) => ({ ...prev, [person.id]: true }))
                      }
                      onError={() =>
                        setFailedPhotos((prev) => ({ ...prev, [person.id]: true }))
                      }
                      className={`absolute inset-0 w-full h-full object-cover saturate-[0.86] contrast-[1.02] transition-opacity duration-300 ${
                        isLoaded ? 'opacity-100' : 'opacity-0'
                      }`}
                    />
                  )}
                  {/* Subtle edge scrim & hairline ring to harmonize varying portrait backdrops */}
                  <div
                    aria-hidden="true"
                    className="pointer-events-none absolute inset-0 bg-gradient-to-t from-[#0E1F38]/28 via-transparent to-[#0E1F38]/8 ring-1 ring-inset ring-[#0E1F38]/10 dark:ring-[#F4EFE6]/10"
                  />
                </div>

                <div className="flex flex-col flex-1 p-4 gap-2.5">
                  <span className="font-mono text-[10px] uppercase tracking-[0.07em] font-semibold text-[#B84310] dark:text-[#F5935A]">
                    {person.role}
                  </span>
                  <h3 className="text-[14.5px] font-semibold leading-snug text-[#0E1F38] dark:text-[#F4EFE6]">
                    {person.name}
                  </h3>
                  <p className="text-[12px] leading-relaxed text-[#3E4F69] dark:text-[#C7BFAF] flex-1">
                    {person.tags.join(' · ')}
                  </p>

                  <div className="mt-2 pt-3 border-t border-[#DFD5C3] dark:border-[#1F365B] grid grid-cols-2 gap-2">
                    <button
                      type="button"
                      onClick={() => copyEmail(person.id, person.email)}
                      aria-label={`Salin alamat email ${person.email}`}
                      title={person.email}
                      className={`inline-flex items-center justify-center gap-1.5 h-10 px-2.5 rounded-lg border text-[12px] font-medium transition-colors cursor-pointer ${
                        isCopied
                          ? 'bg-emerald-50 dark:bg-emerald-950/40 border-emerald-300 dark:border-emerald-700 text-emerald-700 dark:text-emerald-300'
                          : 'bg-[#FDFBF7] dark:bg-[#11223D] border-[#C9BDA7] dark:border-[#2C4770] text-[#0E1F38] dark:text-[#EDE4D3] hover:bg-[#EAE2D3] dark:hover:bg-[#172C4D]'
                      }`}
                    >
                      {isCopied ? <Check className="w-3.5 h-3.5" /> : <Mail className="w-3.5 h-3.5" />}
                      <span>{isCopied ? 'Tersalin' : 'Salin Email'}</span>
                    </button>
                    <a
                      href={person.instagramUrl}
                      target="_blank"
                      rel="noopener noreferrer"
                      aria-label={`Instagram ${person.name}`}
                      className="inline-flex items-center justify-center gap-1.5 h-10 px-2.5 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-[#FDFBF7] dark:bg-[#11223D] text-[#0E1F38] dark:text-[#EDE4D3] hover:bg-[#EAE2D3] dark:hover:bg-[#172C4D] text-[12px] font-medium transition-colors"
                    >
                      <Instagram className="w-3.5 h-3.5" />
                      <span>Instagram</span>
                    </a>
                  </div>
                </div>
              </article>
            );
          })}
        </div>
      </div>
    </section>
  );
};

interface ContactSectionProps {
  onSubmitInquiry: (input: {
    name: string;
    email: string;
    topic: string;
    message: string;
  }) => Promise<void>;
}

const DEFAULT_INQUIRY_TEMPLATE = `Halo Tim Admisi PT Dharma Masagi Indonesia,

Nama / Instansi: 
Keperluan: Pelatihan Vokasi / Sertifikasi BNSP / Aplikasi CBT
Skema yang Diminati: 
Perkiraan Jumlah Peserta: `;

export const ContactSection: React.FC<ContactSectionProps> = ({ onSubmitInquiry }) => {
  const [name, setName] = useState('');
  const [email, setEmail] = useState('');
  const [topic, setTopic] = useState('');
  const [message, setMessage] = useState(DEFAULT_INQUIRY_TEMPLATE);
  const [errors, setErrors] = useState<{ name?: string; email?: string; message?: string }>({});
  const [submitting, setSubmitting] = useState(false);
  const [statusMsg, setStatusMsg] = useState<{ kind: 'ok' | 'bad'; text: string } | null>(null);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setStatusMsg(null);
    const check = validateInquiryInput({ name, email, message });
    setErrors(check.errors);
    if (!check.valid) return;

    setSubmitting(true);
    try {
      await onSubmitInquiry({
        name: name.trim(),
        email: email.trim(),
        topic: topic.trim() || 'Umum',
        message: message.trim(),
      });
      setStatusMsg({
        kind: 'ok',
        text: 'Pesan Anda telah dicatat ke kotak masuk admisi TUK-2121-067. Tim kami akan membalas pada jam kerja (Senin-Jumat 08.00-17.00 WIB).',
      });
      setName('');
      setEmail('');
      setTopic('');
      setMessage(DEFAULT_INQUIRY_TEMPLATE);
      setErrors({});
    } catch {
      setStatusMsg({
        kind: 'bad',
        text: 'Gagal mengirim pesan saat ini. Silakan coba kembali atau hubungi WhatsApp admisi secara langsung.',
      });
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <section id="kontak" className="scroll-mt-20 py-14 lg:py-16">
      <div className="max-w-[1160px] mx-auto px-5">
        <div className="flex flex-col md:flex-row md:items-end justify-between gap-4 pb-6 mb-8 border-b border-[#DFD5C3] dark:border-[#1F365B]">
          <div className="max-w-[660px]">
            <span className="block font-mono text-[11px] uppercase tracking-[0.08em] text-[#B84310] dark:text-[#F5935A] font-semibold mb-2">
              06 &middot; Kontak &amp; Lokasi
            </span>
            <h2 className="text-[24px] sm:text-[30px] font-bold tracking-[-0.025em] leading-[1.18] text-[#0E1F38] dark:text-[#F4EFE6] mb-2">
              Kantor, laboratorium uji, dan admisi
            </h2>
            <p className="text-[14px] leading-relaxed text-[#3E4F69] dark:text-[#C7BFAF]">
              Pendaftaran, konsultasi skema, dan penjadwalan uji kompetensi dilayani pada hari kerja 08.00-17.00 WIB. Kirim pesan melalui formulir atau hubungi kanal di samping.
            </p>
          </div>
          <div className="text-left md:text-right shrink-0">
            <span className="block text-[11px] font-mono uppercase tracking-wider text-[#637083] dark:text-[#8FA0B8]">
              Waktu Layanan
            </span>
            <span className="text-[14px] font-semibold text-[#0E1F38] dark:text-[#F4EFE6]">
              {INSTITUTION_INFO.hours}
            </span>
          </div>
        </div>

        <div className="grid grid-cols-1 lg:grid-cols-[minmax(0,1.06fr)_minmax(0,0.94fr)] gap-5 items-start">
          {/* Contact Form Card */}
          <div className="bg-[#FDFBF7] dark:bg-[#11223D] border border-[#DFD5C3] dark:border-[#1F365B] rounded-xl p-6 shadow-[0_1px_2px_rgba(14,31,56,0.04)]">
            <h3 className="font-mono text-[11px] uppercase tracking-[0.1em] font-semibold text-[#B84310] dark:text-[#F5935A] mb-1.5">
              Formulir Pesan Admisi
            </h3>
            <p className="text-[13px] text-[#3E4F69] dark:text-[#C7BFAF] mb-5">
              Jelaskan kebutuhan Anda. Pesan langsung tersimpan pada panel admisi TUK-2121-067 dan ditindaklanjuti pada hari kerja.
            </p>

            <form onSubmit={handleSubmit} noValidate className="space-y-4">
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                  <label
                    htmlFor="cfName"
                    className="block text-[12.5px] font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1.5"
                  >
                    Nama lengkap <span className="text-red-600 dark:text-red-400">*</span>
                  </label>
                  <input
                    id="cfName"
                    type="text"
                    value={name}
                    onChange={(e) => setName(e.target.value)}
                    placeholder="Nama Anda atau instansi"
                    className="w-full h-11 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-sm text-[#0E1F38] dark:text-[#F4EFE6] placeholder:text-[#637083] dark:placeholder:text-[#8FA0B8] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                  />
                  {errors.name && (
                    <p className="mt-1 text-xs text-red-600 dark:text-red-400">{errors.name}</p>
                  )}
                </div>
                <div>
                  <label
                    htmlFor="cfEmail"
                    className="block text-[12.5px] font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1.5"
                  >
                    Email <span className="text-red-600 dark:text-red-400">*</span>
                  </label>
                  <input
                    id="cfEmail"
                    type="email"
                    value={email}
                    onChange={(e) => setEmail(e.target.value)}
                    placeholder="nama@email.com"
                    className="w-full h-11 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-sm text-[#0E1F38] dark:text-[#F4EFE6] placeholder:text-[#637083] dark:placeholder:text-[#8FA0B8] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                  />
                  {errors.email && (
                    <p className="mt-1 text-xs text-red-600 dark:text-red-400">{errors.email}</p>
                  )}
                </div>
              </div>

              <div>
                <label
                  htmlFor="cfTopic"
                  className="block text-[12.5px] font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1.5"
                >
                  Kebutuhan <span className="text-[#637083] dark:text-[#8FA0B8] font-normal">(opsional)</span>
                </label>
                <select
                  id="cfTopic"
                  value={topic}
                  onChange={(e) => setTopic(e.target.value)}
                  className="w-full h-11 px-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-sm text-[#0E1F38] dark:text-[#F4EFE6] focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                >
                  <option value="">Pilih layanan</option>
                  <option value="Pelatihan Kerja TIK">Pelatihan Kerja TIK</option>
                  <option value="Pelatihan Bisnis & Manajemen">Pelatihan Bisnis &amp; Manajemen</option>
                  <option value="Sertifikasi Kompetensi BNSP">Sertifikasi Kompetensi BNSP</option>
                  <option value="Aplikasi CBT untuk Institusi">Aplikasi CBT untuk Institusi</option>
                  <option value="Kerja Sama Institusi">Kerja Sama Institusi</option>
                </select>
              </div>

              <div>
                <label
                  htmlFor="cfMessage"
                  className="block text-[12.5px] font-medium text-[#1D2D46] dark:text-[#EDE4D3] mb-1.5"
                >
                  Pesan <span className="text-red-600 dark:text-red-400">*</span>
                </label>
                <textarea
                  id="cfMessage"
                  rows={6}
                  value={message}
                  onChange={(e) => setMessage(e.target.value)}
                  placeholder="Tuliskan instansi/latar belakang, skema yang diminati, perkiraan jumlah peserta, atau jadwal yang diinginkan..."
                  className="w-full p-3 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] text-sm text-[#0E1F38] dark:text-[#F4EFE6] placeholder:text-[#637083] dark:placeholder:text-[#8FA0B8] leading-relaxed focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
                />
                {errors.message && (
                  <p className="mt-1 text-xs text-red-600 dark:text-red-400">{errors.message}</p>
                )}
              </div>

              <div className="flex flex-wrap items-center gap-4 pt-1">
                <button
                  type="submit"
                  disabled={submitting}
                  className="inline-flex items-center gap-2 h-11 px-5 rounded-lg bg-[#E05A1E] dark:bg-[#F27435] text-white dark:text-[#0A1628] text-sm font-semibold hover:bg-[#C94B14] dark:hover:bg-[#FF8A4F] disabled:opacity-60 transition-colors cursor-pointer"
                >
                  <Send className="w-4 h-4" />
                  <span>{submitting ? 'Mengirim...' : 'Kirim Pesan'}</span>
                </button>
                <span className="text-[12.5px] text-[#637083] dark:text-[#8FA0B8]">
                  atau langsung ke WhatsApp{' '}
                  <a
                    href={INSTITUTION_INFO.whatsappUrl}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="text-[#B84310] dark:text-[#F5935A] font-semibold hover:underline underline-offset-4"
                  >
                    {INSTITUTION_INFO.phoneDisplay}
                  </a>
                </span>
              </div>

              {statusMsg && (
                <div
                  role="status"
                  aria-live="polite"
                  className={`p-3.5 rounded-lg border text-[13px] leading-relaxed ${
                    statusMsg.kind === 'ok'
                      ? 'bg-emerald-50 dark:bg-emerald-950/40 border-emerald-200 dark:border-emerald-800 text-emerald-800 dark:text-emerald-300'
                      : 'bg-red-50 dark:bg-red-950/40 border-red-200 dark:border-red-800 text-red-700 dark:text-red-300'
                  }`}
                >
                  {statusMsg.text}
                </div>
              )}
            </form>
          </div>

          {/* Right column: Locations & Direct Contact */}
          <div className="space-y-4">
            <div className="bg-[#FDFBF7] dark:bg-[#11223D] border border-[#DFD5C3] dark:border-[#1F365B] rounded-xl p-5 shadow-[0_1px_2px_rgba(14,31,56,0.04)]">
              <h3 className="font-mono text-[11px] uppercase tracking-[0.09em] font-semibold text-[#637083] dark:text-[#8FA0B8] mb-2 flex items-center gap-1.5">
                <MapPin className="w-3.5 h-3.5 text-[#B84310] dark:text-[#F5935A]" />
                Kantor Administrasi
              </h3>
              <p className="text-[13.5px] leading-relaxed text-[#0E1F38] dark:text-[#F4EFE6] mb-1.5">
                {INSTITUTION_INFO.officeAddress}
              </p>
              <p className="text-[12.5px] text-[#637083] dark:text-[#8FA0B8] mb-3">
                Pendaftaran, administrasi, dan penerbitan sertifikat.
              </p>
              <a
                href={INSTITUTION_INFO.officeMapUrl}
                target="_blank"
                rel="noopener noreferrer"
                className="inline-flex items-center gap-1 text-[12.5px] font-semibold text-[#B84310] dark:text-[#F5935A] hover:underline underline-offset-4"
              >
                Buka peta kantor <ExternalLink className="w-3.5 h-3.5" />
              </a>
            </div>

            <div className="bg-[#FDFBF7] dark:bg-[#11223D] border border-[#DFD5C3] dark:border-[#1F365B] rounded-xl p-5 shadow-[0_1px_2px_rgba(14,31,56,0.04)]">
              <h3 className="font-mono text-[11px] uppercase tracking-[0.09em] font-semibold text-[#637083] dark:text-[#8FA0B8] mb-2 flex items-center gap-1.5">
                <MapPin className="w-3.5 h-3.5 text-[#B84310] dark:text-[#F5935A]" />
                Laboratorium Uji TUK
              </h3>
              <p className="text-[13.5px] leading-relaxed text-[#0E1F38] dark:text-[#F4EFE6] mb-1.5">
                {INSTITUTION_INFO.labAddress}
              </p>
              <p className="text-[12.5px] text-[#637083] dark:text-[#8FA0B8] mb-3">
                Uji kompetensi tatap muka dilaksanakan di lokasi ini.
              </p>
              <a
                href={INSTITUTION_INFO.labMapUrl}
                target="_blank"
                rel="noopener noreferrer"
                className="inline-flex items-center gap-1 text-[12.5px] font-semibold text-[#B84310] dark:text-[#F5935A] hover:underline underline-offset-4"
              >
                Buka peta laboratorium <ExternalLink className="w-3.5 h-3.5" />
              </a>
            </div>

            <div className="bg-[#FDFBF7] dark:bg-[#11223D] border border-[#DFD5C3] dark:border-[#1F365B] rounded-xl p-5 shadow-[0_1px_2px_rgba(14,31,56,0.04)]">
              <h3 className="font-mono text-[11px] uppercase tracking-[0.09em] font-semibold text-[#637083] dark:text-[#8FA0B8] mb-2 flex items-center gap-1.5">
                <MessageCircle className="w-3.5 h-3.5 text-[#B84310] dark:text-[#F5935A]" />
                Kontak Langsung
              </h3>
              <p className="text-[14px] font-medium text-[#0E1F38] dark:text-[#F4EFE6] space-y-1 mb-2">
                <a
                  href={INSTITUTION_INFO.phoneHref}
                  className="block hover:text-[#B84310] dark:hover:text-[#F5935A]"
                >
                  {INSTITUTION_INFO.phoneDisplay}
                </a>
                <a
                  href={`mailto:${INSTITUTION_INFO.email}`}
                  className="block hover:text-[#B84310] dark:hover:text-[#F5935A]"
                >
                  {INSTITUTION_INFO.email}
                </a>
              </p>
              <p className="text-[12.5px] text-[#637083] dark:text-[#8FA0B8] mb-3">
                WhatsApp aktif pada jam kerja. Sertakan nama program pada pesan pertama.
              </p>
              <a
                href={INSTITUTION_INFO.whatsappUrl}
                target="_blank"
                rel="noopener noreferrer"
                className="inline-flex items-center gap-1 text-[12.5px] font-semibold text-[#B84310] dark:text-[#F5935A] hover:underline underline-offset-4"
              >
                Buka WhatsApp <ExternalLink className="w-3.5 h-3.5" />
              </a>
            </div>
          </div>
        </div>
      </div>
    </section>
  );
};

interface FooterProps {
  onOpenVerify: () => void;
  onOpenAuth: () => void;
}

export const SiteFooter: React.FC<FooterProps> = ({ onOpenVerify, onOpenAuth }) => {
  return (
    <footer className="bg-[#0B182E] dark:bg-[#060E1B] text-[#EDE4D3] border-t border-[#1F365B] py-12">
      <div className="max-w-[1160px] mx-auto px-5">
        <div className="grid grid-cols-1 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.4fr)] gap-10 pb-10 border-b border-[#F4EFE6]/10">
          <div>
            <img
              src={DMI_FOOTER_LOGO}
              alt="PT Dharma Masagi Indonesia"
              className="h-10 w-auto object-contain mb-4 rounded-md bg-[#FAF7F0] px-2 py-1"
            />
            <p className="text-[13px] leading-relaxed text-[#C7BFAF] max-w-[42ch] mb-3">
              Tempat Uji Kompetensi {INSTITUTION_INFO.tukCode} di bawah induk{' '}
              {INSTITUTION_INFO.parentLsp} ({INSTITUTION_INFO.bnspLicense}). Pelatihan vokasi TIK, manajemen bisnis, sertifikasi BNSP, dan penyedia aplikasi CBT di Kota Bekasi.
            </p>
            <p className="font-mono text-[11px] text-[#F5935A]">
              {INSTITUTION_INFO.tukCode} &middot; {INSTITUTION_INFO.bnspLicense}
            </p>
          </div>

          <div className="grid grid-cols-2 sm:grid-cols-3 gap-6 text-[13px]">
            <div>
              <h4 className="font-mono text-[11px] uppercase tracking-wider text-[#F4EFE6] font-semibold mb-3">
                Navigasi
              </h4>
              <ul className="space-y-2 text-[#C7BFAF]">
                <li>
                  <a href="#tentang" className="hover:text-[#F5935A] transition-colors">
                    Profil &amp; Visi Misi
                  </a>
                </li>
                <li>
                  <a href="#layanan" className="hover:text-[#F5935A] transition-colors">
                    Empat Pilar Layanan
                  </a>
                </li>
                <li>
                  <a href="#katalog" className="hover:text-[#F5935A] transition-colors">
                    Katalog Skema
                  </a>
                </li>
                <li>
                  <a href="#mitra" className="hover:text-[#F5935A] transition-colors">
                    14 Institusi Mitra
                  </a>
                </li>
                <li>
                  <a href="#asesor" className="hover:text-[#F5935A] transition-colors">
                    Asesor &amp; Trainer
                  </a>
                </li>
              </ul>
            </div>

            <div>
              <h4 className="font-mono text-[11px] uppercase tracking-wider text-[#F4EFE6] font-semibold mb-3">
                Portal &amp; Layanan
              </h4>
              <ul className="space-y-2 text-[#C7BFAF]">
                <li>
                  <button
                    type="button"
                    onClick={onOpenVerify}
                    className="hover:text-[#F5935A] transition-colors cursor-pointer text-left"
                  >
                    Verifikasi Sertifikat WebP
                  </button>
                </li>
                <li>
                  <button
                    type="button"
                    onClick={onOpenAuth}
                    className="hover:text-[#F5935A] transition-colors cursor-pointer text-left"
                  >
                    Masuk Peserta / Admin
                  </button>
                </li>
                <li>
                  <a href="#kontak" className="hover:text-[#F5935A] transition-colors">
                    Formulir Admisi
                  </a>
                </li>
              </ul>
            </div>

            <div>
              <h4 className="font-mono text-[11px] uppercase tracking-wider text-[#F4EFE6] font-semibold mb-3">
                Kanal Resmi
              </h4>
              <ul className="space-y-2 text-[#C7BFAF]">
                <li>
                  <a
                    href={`mailto:${INSTITUTION_INFO.email}`}
                    className="hover:text-[#F5935A] transition-colors"
                  >
                    {INSTITUTION_INFO.email}
                  </a>
                </li>
                <li>
                  <a
                    href={INSTITUTION_INFO.whatsappUrl}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="hover:text-[#F5935A] transition-colors"
                  >
                    WhatsApp Admisi
                  </a>
                </li>
                <li>
                  <a
                    href={INSTITUTION_INFO.labMapUrl}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="hover:text-[#F5935A] transition-colors"
                  >
                    Lab TUK Bantargebang
                  </a>
                </li>
              </ul>
            </div>
          </div>
        </div>

        <div className="pt-6 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-2 text-[12px] text-[#8FA0B8]">
          <p>&copy; 2026 PT. Dharma Masagi Indonesia. Seluruh hak cipta dilindungi.</p>
          <p className="font-mono text-[11px]">Jatiasih &amp; Bantargebang, Kota Bekasi</p>
        </div>
      </div>
    </footer>
  );
};
