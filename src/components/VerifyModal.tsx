import React, { useEffect, useState } from 'react';
import {
  Check,
  Copy,
  Download,
  Maximize2,
  ShieldAlert,
  ShieldCheck,
  X,
  XCircle,
} from 'lucide-react';
import type { Certificate } from '../types/domain';
import { certDigest, groupHash, isValidCertificateId } from '../utils/crypto';
import {
  downloadCertificateWebp,
  renderCertificateToWebp,
  type RenderedWebpCertificate,
} from '../utils/certificateExport';

interface VerifyBandProps {
  onOpenVerify: (presetId?: string) => void;
}

export const VerifyBand: React.FC<VerifyBandProps> = ({ onOpenVerify }) => {
  return (
    <section
      id="verifikasi"
      className="scroll-mt-20 py-14 lg:py-16 bg-[#EAE2D3]/75 dark:bg-[#11223D]/70 border-b border-[#DFD5C3] dark:border-[#1F365B]"
    >
      <div className="max-w-[1160px] mx-auto px-5 grid grid-cols-1 lg:grid-cols-[minmax(0,1.15fr)_minmax(0,0.85fr)] gap-10 items-start">
        <div>
          <span className="block font-mono text-[11px] uppercase tracking-[0.08em] text-[#B84310] dark:text-[#F5935A] font-semibold mb-2">
            03 &middot; Verifikasi Sertifikat
          </span>
          <h2 className="text-[24px] sm:text-[32px] font-bold tracking-[-0.025em] leading-[1.16] text-[#0E1F38] dark:text-[#F4EFE6] mb-3">
            Periksa keaslian sertifikat dalam satu langkah.
          </h2>
          <p className="text-[14.5px] leading-[1.68] text-[#3E4F69] dark:text-[#C7BFAF] max-w-[56ch] mb-6">
            Setiap sertifikat yang diterbitkan TUK-2121-067 memiliki ID unik, pratinjau visual ringan berformat WebP, dan cap integritas SHA-256 atas data pemegangnya. Pemeriksaan tidak memerlukan akun dan tidak menampilkan data melebihi yang tercetak pada sertifikat.
          </p>

          <ol className="space-y-3 mb-7 text-[13.5px] text-[#1D2D46] dark:text-[#EDE4D3]">
            {[
              'Masukkan ID yang tercetak pada sertifikat.',
              'Sistem mencocokkan skema, asesor, dan nomor registrasi BNSP lalu menampilkan pratinjau sertifikat WebP ringan.',
              'Cap SHA-256 dihitung ulang di peramban atas himpunan field yang sama untuk memastikan keutuhan data.',
            ].map((step, i) => (
              <li key={step} className="flex items-start gap-3">
                <span className="w-6 h-6 rounded-md bg-[#FBF0E6] dark:bg-[#F27435]/12 border border-[#ECC3A8] dark:border-[#F27435]/35 font-mono text-[11px] font-semibold text-[#B84310] dark:text-[#F5935A] flex items-center justify-center shrink-0 mt-0.5 tabular-nums">
                  {i + 1}
                </span>
                <span>{step}</span>
              </li>
            ))}
          </ol>

          <div className="flex flex-wrap items-center gap-4">
            <button
              type="button"
              onClick={() => onOpenVerify()}
              className="inline-flex items-center gap-2 h-11 px-5 rounded-lg bg-[#0E1F38] dark:bg-[#EDE4D3] text-[#FDFBF7] dark:text-[#0A1628] text-sm font-semibold hover:bg-[#183157] dark:hover:bg-[#F7F1E6] transition-colors cursor-pointer"
            >
              <ShieldCheck className="w-4 h-4" />
              <span>Buka Verifikasi</span>
            </button>
            <span className="text-xs text-[#637083] dark:text-[#8FA0B8]">
              Tanpa login. Pratinjau WebP ringan &amp; cap SHA-256.
            </span>
          </div>
        </div>

        {/* Format Spec & Sample IDs */}
        <div className="bg-[#FDFBF7] dark:bg-[#0C1A30] border border-[#DFD5C3] dark:border-[#1F365B] rounded-xl p-5 shadow-[0_1px_2px_rgba(14,31,56,0.04)]">
          <div className="font-mono text-[10.5px] uppercase tracking-wider text-[#637083] dark:text-[#8FA0B8] mb-1">
            Format ID Sertifikat
          </div>
          <code className="block font-mono text-sm font-semibold text-[#0E1F38] dark:text-[#F5935A] mb-4">
            DMI-BNSP-YYYY-XX-NNNN
          </code>

          <div className="space-y-2 mb-4">
            {['DMI-BNSP-2026-BI-0042', 'DMI-BNSP-2026-DS-0108'].map((sampleId) => (
              <button
                key={sampleId}
                type="button"
                onClick={() => onOpenVerify(sampleId)}
                data-testid={`sample-cert-${sampleId}`}
                className="w-full h-11 px-3.5 rounded-lg bg-[#F5F0E6] dark:bg-[#11223D] border border-[#C9BDA7] dark:border-[#2C4770] hover:border-[#E05A1E] dark:hover:border-[#F27435] flex items-center justify-between font-mono text-xs text-[#0E1F38] dark:text-[#F4EFE6] transition-colors cursor-pointer"
              >
                <span>{sampleId}</span>
                <span className="text-[#B84310] dark:text-[#F5935A] font-semibold">Uji</span>
              </button>
            ))}
          </div>

          <div className="grid grid-cols-2 gap-2 text-xs pt-3 border-t border-[#DFD5C3] dark:border-[#1F365B] mb-3">
            <div className="flex items-center gap-2 text-[#3E4F69] dark:text-[#C7BFAF]">
              <code className="font-mono font-semibold text-[#0E1F38] dark:text-[#F4EFE6]">BI</code>
              <span>Business Intelligence</span>
            </div>
            <div className="flex items-center gap-2 text-[#3E4F69] dark:text-[#C7BFAF]">
              <code className="font-mono font-semibold text-[#0E1F38] dark:text-[#F4EFE6]">DS</code>
              <span>Data Science</span>
            </div>
          </div>
          <p className="text-[11.5px] text-[#637083] dark:text-[#8FA0B8] leading-relaxed">
            Klik salah satu ID untuk langsung membuka dialog verifikasi beserta pratinjau sertifikat WebP.
          </p>
        </div>
      </div>
    </section>
  );
};

interface VerifyModalProps {
  open: boolean;
  initialId?: string;
  onClose: () => void;
  onLookupCertificate: (certId: string) => Promise<Certificate | null>;
}

export const VerifyModal: React.FC<VerifyModalProps> = ({
  open,
  initialId = '',
  onClose,
  onLookupCertificate,
}) => {
  const [certInput, setCertInput] = useState(initialId);
  const [loading, setLoading] = useState(false);
  const [checkedId, setCheckedId] = useState('');
  const [result, setResult] = useState<Certificate | null | undefined>(undefined);
  const [checkedTimestamp, setCheckedTimestamp] = useState('');
  const [copiedHash, setCopiedHash] = useState(false);
  const [webpPreview, setWebpPreview] = useState<RenderedWebpCertificate | null>(null);
  const [renderingWebp, setRenderingWebp] = useState(false);
  const [zoomed, setZoomed] = useState(false);

  const runVerify = async (rawId: string) => {
    const clean = rawId.trim().toUpperCase();
    setCertInput(clean);
    setCheckedId(clean);
    setWebpPreview(null);
    setZoomed(false);
    if (!clean) {
      setResult(undefined);
      return;
    }
    setLoading(true);
    try {
      const found = await onLookupCertificate(clean);
      setResult(found);
      setCheckedTimestamp(
        new Intl.DateTimeFormat('id-ID', {
          day: 'numeric',
          month: 'long',
          year: 'numeric',
          hour: '2-digit',
          minute: '2-digit',
          timeZone: 'Asia/Jakarta',
        }).format(new Date()) + ' WIB'
      );
    } catch {
      setResult(null);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    if (open && initialId) {
      void runVerify(initialId);
    } else if (!open) {
      setResult(undefined);
      setCheckedId('');
      setCertInput('');
      setWebpPreview(null);
      setZoomed(false);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open, initialId]);

  // Escape key closing & body scroll lock
  useEffect(() => {
    if (!open) return;
    const prevOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') {
        if (zoomed) setZoomed(false);
        else onClose();
      }
    };
    window.addEventListener('keydown', onKeyDown);
    return () => {
      document.body.style.overflow = prevOverflow;
      window.removeEventListener('keydown', onKeyDown);
    };
  }, [open, zoomed, onClose]);

  // Render crisp lightweight WebP visual proof whenever a certificate result is found
  useEffect(() => {
    let cancelled = false;
    if (!result) {
      setWebpPreview(null);
      setRenderingWebp(false);
      return;
    }
    setRenderingWebp(true);
    void renderCertificateToWebp(result)
      .then((rendered) => {
        if (!cancelled) {
          setWebpPreview(rendered);
        }
      })
      .catch(() => {
        if (!cancelled) setWebpPreview(null);
      })
      .finally(() => {
        if (!cancelled) setRenderingWebp(false);
      });

    return () => {
      cancelled = true;
    };
  }, [result]);

  if (!open) return null;

  const digest = result ? certDigest(result.certId, result) : '';
  const wellFormed = checkedId ? isValidCertificateId(checkedId) : false;

  const copyDigest = async () => {
    if (!digest) return;
    try {
      await navigator.clipboard.writeText(digest);
    } catch {
      // ignore
    }
    setCopiedHash(true);
    window.setTimeout(() => setCopiedHash(false), 1800);
  };

  return (
    <>
      <div
        className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-[#0A1628]/55 dark:bg-[#050C18]/70 backdrop-blur-md"
        role="dialog"
        aria-modal="true"
        aria-labelledby="verifyModalTitle"
        onClick={(e) => {
          if (e.target === e.currentTarget) onClose();
        }}
      >
        <div className="w-full max-w-[680px] max-h-[90vh] flex flex-col overflow-hidden bg-[#FDFBF7]/92 dark:bg-[#11223D]/90 backdrop-blur-xl backdrop-saturate-150 border border-white/60 dark:border-[#2C4770]/75 ring-1 ring-[#0E1F38]/8 dark:ring-white/10 rounded-2xl shadow-[0_24px_64px_rgba(10,22,40,0.28)] dark:shadow-[0_24px_64px_rgba(0,0,0,0.55)]">
          <div className="shrink-0 px-6 py-4 border-b border-[#DFD5C3]/80 dark:border-[#243D66]/80 flex items-start justify-between gap-4">
            <div>
              <h2 id="verifyModalTitle" className="text-lg font-bold text-[#0E1F38] dark:text-[#F4EFE6]">
                Verifikasi Sertifikat BNSP
              </h2>
              <p className="text-xs text-[#637083] dark:text-[#8FA0B8]">
                Pratinjau sertifikat WebP &amp; cap integritas SHA-256 · TUK-2121-067
              </p>
            </div>
            <button
              type="button"
              onClick={onClose}
              aria-label="Tutup dialog verifikasi"
              className="w-9 h-9 rounded-lg border border-[#DFD5C3] dark:border-[#2C4770] flex items-center justify-center text-[#637083] dark:text-[#8FA0B8] hover:text-[#0E1F38] dark:hover:text-[#F4EFE6] cursor-pointer shrink-0"
            >
              <X className="w-4 h-4" />
            </button>
          </div>

          <div className="p-6 space-y-4 overflow-y-auto flex-1">
            <form
              onSubmit={(e) => {
                e.preventDefault();
                void runVerify(certInput);
              }}
              className="flex flex-col sm:flex-row gap-2.5"
            >
              <input
                type="text"
                value={certInput}
                onChange={(e) => setCertInput(e.target.value)}
                data-testid="verify-cert-input"
                placeholder="DMI-BNSP-2026-BI-0042"
                aria-label="ID sertifikat"
                className="flex-1 h-11 px-3.5 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] bg-white dark:bg-[#0C1A30] font-mono text-sm text-[#0E1F38] dark:text-[#F4EFE6] uppercase focus:outline-none focus:border-[#E05A1E] dark:focus:border-[#F27435]"
              />
              <button
                type="submit"
                disabled={loading}
                data-testid="verify-submit-btn"
                className="h-11 px-5 rounded-lg bg-[#E05A1E] dark:bg-[#F27435] text-white dark:text-[#0A1628] text-sm font-semibold hover:bg-[#C94B14] dark:hover:bg-[#FF8A4F] disabled:opacity-60 transition-colors cursor-pointer shrink-0"
              >
                {loading ? 'Memeriksa...' : 'Verifikasi'}
              </button>
            </form>

            <div className="flex flex-wrap items-center gap-2 text-xs text-[#637083] dark:text-[#8FA0B8]">
              <span>Coba contoh:</span>
              {['DMI-BNSP-2026-BI-0042', 'DMI-BNSP-2026-DS-0108'].map((id) => (
                <button
                  key={id}
                  type="button"
                  onClick={() => void runVerify(id)}
                  className="font-mono text-[11.5px] px-2.5 py-1 rounded-md border border-[#DFD5C3] dark:border-[#2C4770] hover:border-[#E05A1E] dark:hover:border-[#F27435] text-[#0E1F38] dark:text-[#EDE4D3] cursor-pointer"
                >
                  {id}
                </button>
              ))}
            </div>

            <div aria-live="polite" data-testid="verify-result-box">
              {result === undefined && !loading && (
                <div className="p-6 text-center rounded-xl border border-dashed border-[#C9BDA7] dark:border-[#2C4770] text-sm text-[#637083] dark:text-[#8FA0B8]">
                  Masukkan ID sertifikat untuk memulai pemeriksaan.
                </div>
              )}

              {result === null && !loading && (
                <div className="rounded-xl border border-red-200 dark:border-red-900 bg-red-50/70 dark:bg-red-950/30 overflow-hidden">
                  <div className="px-4 py-3 border-b border-red-200 dark:border-red-900 flex items-center justify-between gap-2">
                    <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-red-700 dark:text-red-400">
                      <XCircle className="w-4 h-4" />
                      Tidak Terverifikasi
                    </span>
                    <span className="font-mono text-xs text-red-700 dark:text-red-300">
                      {checkedId}
                    </span>
                  </div>
                  <div className="p-4 text-[13px]">
                    <strong className="block text-[#0E1F38] dark:text-[#F4EFE6] mb-1">
                      {wellFormed
                        ? 'ID tidak terdaftar pada basis data TUK'
                        : 'Format ID tidak dikenali'}
                    </strong>
                    <p className="text-[#3E4F69] dark:text-[#C7BFAF] leading-relaxed">
                      {wellFormed
                        ? 'Format ID benar, namun tidak ada kredensial dengan nomor tersebut. Periksa kembali karakter pada sertifikat atau hubungi admisi.'
                        : 'Format yang berlaku adalah DMI-BNSP-TAHUN-KODE-NOMOR, contoh DMI-BNSP-2026-BI-0042.'}
                    </p>
                  </div>
                </div>
              )}

              {result && !loading && (
                <div
                  className={`rounded-xl border overflow-hidden ${
                    result.status === 'revoked'
                      ? 'border-amber-300 dark:border-amber-800 bg-amber-50/40 dark:bg-amber-950/20'
                      : 'border-emerald-200 dark:border-emerald-800 bg-[#FDFBF7] dark:bg-[#0C1A30]'
                  }`}
                >
                  <div
                    className={`px-4 py-3 border-b flex flex-wrap items-center justify-between gap-2 ${
                      result.status === 'revoked'
                        ? 'border-amber-200 dark:border-amber-800 bg-amber-50 dark:bg-amber-950/40'
                        : 'border-emerald-200 dark:border-emerald-800 bg-emerald-50/70 dark:bg-emerald-950/40'
                    }`}
                  >
                    <span
                      className={`inline-flex items-center gap-1.5 text-xs font-semibold ${
                        result.status === 'revoked'
                          ? 'text-amber-800 dark:text-amber-300'
                          : 'text-emerald-800 dark:text-emerald-300'
                      }`}
                    >
                      {result.status === 'revoked' ? (
                        <>
                          <ShieldAlert className="w-4 h-4" />
                          Sertifikat Dicabut (Revoked)
                        </>
                      ) : (
                        <>
                          <ShieldCheck className="w-4 h-4" />
                          Terverifikasi / Sertifikat BNSP Valid
                        </>
                      )}
                    </span>
                    <span className="font-mono text-xs font-semibold text-[#0E1F38] dark:text-[#F4EFE6]">
                      {result.certId}
                    </span>
                  </div>

                  <div className="p-5 space-y-4">
                    {/* WebP Visual Certificate Card */}
                    <div className="space-y-2">
                      <div className="flex flex-wrap items-center justify-between gap-2">
                        <span className="font-mono text-[10.5px] uppercase tracking-wider text-[#637083] dark:text-[#8FA0B8] font-semibold">
                          Pratinjau Sertifikat Digital
                          {webpPreview && (
                            <span className="ml-2 text-[#B84310] dark:text-[#F5935A]">
                              {webpPreview.mimeType === 'image/webp' ? 'WEBP' : 'PNG'} &middot;{' '}
                              {webpPreview.sizeKb} KB
                            </span>
                          )}
                        </span>
                        {webpPreview && (
                          <div className="flex items-center gap-2">
                            <button
                              type="button"
                              onClick={() => setZoomed(true)}
                              data-testid="verify-webp-zoom-btn"
                              className="inline-flex items-center gap-1 h-7 px-2.5 rounded-md border border-[#C9BDA7] dark:border-[#2C4770] text-[11px] font-medium text-[#0E1F38] dark:text-[#EDE4D3] hover:bg-[#EAE2D3] dark:hover:bg-[#172C4D] cursor-pointer"
                            >
                              <Maximize2 className="w-3 h-3" />
                              Perbesar
                            </button>
                            <button
                              type="button"
                              onClick={() => void downloadCertificateWebp(result)}
                              data-testid="verify-webp-download-btn"
                              className="inline-flex items-center gap-1 h-7 px-2.5 rounded-md bg-[#0E1F38] dark:bg-[#EDE4D3] text-[#FDFBF7] dark:text-[#0A1628] text-[11px] font-semibold hover:opacity-90 cursor-pointer"
                            >
                              <Download className="w-3 h-3" />
                              Simpan WebP
                            </button>
                          </div>
                        )}
                      </div>

                      <div className="rounded-xl border border-[#C9BDA7] dark:border-[#1F365B] bg-[#EAE2D3] dark:bg-[#11223D] p-2 overflow-hidden">
                        {renderingWebp ? (
                          <div className="aspect-[1400/990] w-full rounded-lg bg-[#DFD5C3] dark:bg-[#172C4D] animate-pulse flex items-center justify-center text-xs text-[#637083] dark:text-[#8FA0B8]">
                            Menyiapkan pratinjau sertifikat WebP...
                          </div>
                        ) : webpPreview ? (
                          <button
                            type="button"
                            onClick={() => setZoomed(true)}
                            aria-label={`Perbesar pratinjau sertifikat ${result.certId}`}
                            className="block w-full rounded-lg overflow-hidden shadow-sm hover:opacity-95 transition-opacity cursor-zoom-in"
                          >
                            <img
                              src={webpPreview.dataUrl}
                              alt={`Sertifikat Kompetensi ${result.certId} atas nama ${result.holder}`}
                              data-testid="verify-cert-webp-img"
                              className="w-full h-auto block"
                            />
                          </button>
                        ) : null}
                      </div>
                    </div>

                    <div>
                      <div className="text-lg font-bold text-[#0E1F38] dark:text-[#F4EFE6]">
                        {result.holder}
                      </div>
                      <div className="text-sm text-[#B84310] dark:text-[#F5935A] font-medium">
                        {result.scheme}
                      </div>
                    </div>

                    <dl className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs pt-3 border-t border-[#DFD5C3] dark:border-[#1F365B]">
                      <div>
                        <dt className="text-[#637083] dark:text-[#8FA0B8]">Skema / Grup Unit</dt>
                        <dd className="font-medium text-[#0E1F38] dark:text-[#F4EFE6] mt-0.5">
                          {result.scheme} / {result.unitGroup}
                        </dd>
                      </div>
                      <div>
                        <dt className="text-[#637083] dark:text-[#8FA0B8]">Asesor</dt>
                        <dd className="font-medium text-[#0E1F38] dark:text-[#F4EFE6] mt-0.5">
                          {result.assessor}
                        </dd>
                      </div>
                      <div>
                        <dt className="text-[#637083] dark:text-[#8FA0B8]">No. Registrasi BNSP</dt>
                        <dd className="font-mono font-medium text-[#0E1F38] dark:text-[#F4EFE6] mt-0.5">
                          {result.regBnsp}
                        </dd>
                      </div>
                      <div>
                        <dt className="text-[#637083] dark:text-[#8FA0B8]">Masa Berlaku</dt>
                        <dd className="font-medium text-[#0E1F38] dark:text-[#F4EFE6] mt-0.5">
                          {result.issuedLabel} s/d {result.validLabel}
                        </dd>
                      </div>
                      <div>
                        <dt className="text-[#637083] dark:text-[#8FA0B8]">Lembaga</dt>
                        <dd className="font-medium text-[#0E1F38] dark:text-[#F4EFE6] mt-0.5">
                          {result.tuk}
                        </dd>
                      </div>
                      <div>
                        <dt className="text-[#637083] dark:text-[#8FA0B8]">Induk LSP</dt>
                        <dd className="font-medium text-[#0E1F38] dark:text-[#F4EFE6] mt-0.5">
                          {result.lsp}
                        </dd>
                      </div>
                    </dl>

                    <div className="p-3.5 rounded-lg bg-[#EAE2D3]/65 dark:bg-[#11223D] border border-[#DFD5C3] dark:border-[#1F365B]">
                      <div className="flex items-center justify-between text-[11px] font-mono uppercase tracking-wider text-[#637083] dark:text-[#8FA0B8] mb-1.5">
                        <span>Cap Integritas / SHA-256</span>
                        <button
                          type="button"
                          onClick={copyDigest}
                          className="inline-flex items-center gap-1 text-[#B84310] dark:text-[#F5935A] font-semibold cursor-pointer"
                        >
                          {copiedHash ? <Check className="w-3 h-3" /> : <Copy className="w-3 h-3" />}
                          {copiedHash ? 'Tersalin' : 'Salin'}
                        </button>
                      </div>
                      <div
                        data-testid="verify-sha256-digest"
                        className="font-mono text-[11.5px] leading-relaxed text-[#0E1F38] dark:text-[#EDE4D3] break-all"
                      >
                        {groupHash(digest)}
                      </div>
                    </div>

                    <p className="text-[11.5px] text-[#637083] dark:text-[#8FA0B8]">
                      Diperiksa pada {checkedTimestamp} &middot; status{' '}
                      {result.status === 'revoked'
                        ? 'dicabut'
                        : `berlaku hingga ${result.validLabel}`}
                    </p>
                  </div>
                </div>
              )}
            </div>
          </div>

          <div className="shrink-0 px-6 py-3.5 border-t border-[#DFD5C3]/80 dark:border-[#243D66]/80 flex items-center justify-between gap-4 bg-[#EAE2D3]/65 dark:bg-[#0C1A30]/80">
            <span className="text-[11.5px] text-[#637083] dark:text-[#8FA0B8]">
              Validasi resmi TUK-2121-067 · PT Dharma Masagi Indonesia
            </span>
            <button
              type="button"
              onClick={onClose}
              className="h-9 px-3.5 rounded-lg border border-[#C9BDA7] dark:border-[#2C4770] text-xs font-medium text-[#0E1F38] dark:text-[#EDE4D3] hover:bg-[#EAE2D3] dark:hover:bg-[#172C4D] cursor-pointer"
            >
              Tutup
            </button>
          </div>
        </div>
      </div>

      {/* Fullscreen WebP Lightbox */}
      {zoomed && webpPreview && result && (
        <div
          className="fixed inset-0 z-[60] flex items-center justify-center p-4 bg-[#050C18]/78 backdrop-blur-lg"
          role="dialog"
          aria-modal="true"
          aria-label={`Pratinjau penuh sertifikat ${result.certId}`}
          onClick={(e) => {
            if (e.target === e.currentTarget) setZoomed(false);
          }}
        >
          <div className="relative max-w-[1120px] w-full space-y-3">
            <div className="flex items-center justify-between text-[#F4EFE6] text-xs">
              <span className="font-mono">
                {result.certId} &middot; {webpPreview.width}&times;{webpPreview.height}px &middot;{' '}
                {webpPreview.mimeType === 'image/webp' ? 'WebP' : 'PNG'} ({webpPreview.sizeKb} KB)
              </span>
              <div className="flex items-center gap-2">
                <button
                  type="button"
                  onClick={() => void downloadCertificateWebp(result)}
                  className="inline-flex items-center gap-1.5 h-8 px-3 rounded-lg bg-[#EDE4D3] text-[#0A1628] font-semibold hover:bg-[#F7F1E6] cursor-pointer"
                >
                  <Download className="w-3.5 h-3.5" />
                  Simpan WebP
                </button>
                <button
                  type="button"
                  onClick={() => setZoomed(false)}
                  aria-label="Tutup pratinjau penuh"
                  className="w-8 h-8 rounded-lg bg-[#F4EFE6]/10 hover:bg-[#F4EFE6]/20 flex items-center justify-center cursor-pointer"
                >
                  <X className="w-4 h-4" />
                </button>
              </div>
            </div>
            <img
              src={webpPreview.dataUrl}
              alt={`Sertifikat Kompetensi ${result.certId} resolusi penuh`}
              className="w-full h-auto rounded-xl shadow-2xl border border-[#F4EFE6]/15"
            />
          </div>
        </div>
      )}
    </>
  );
};
