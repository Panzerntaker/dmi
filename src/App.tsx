import { useEffect, useMemo, useState } from 'react';
import {
  addAdminRecord,
  cancelOwnRegistration,
  createInquiry,
  createRegistration,
  deleteProgramFromApi,
  fetchAdminAllowlist,
  fetchAllCertificates,
  fetchAllInquiries,
  fetchAllRegistrations,
  fetchCurrentUser,
  fetchMyRegistrations,
  fetchPrograms,
  isApiConfigured,
  issueCertificate,
  loginWithEmail,
  logoutSession,
  lookupCertificateById,
  registerWithEmail,
  confirmPasswordReset,
  readResetPasswordParams,
  removeAdminRecord,
  requestPasswordReset,
  resendEmailVerification,
  saveProgramToApi,
  updateCertificateStatus,
  updateInquiryStatus,
  updateRegistrationByAdmin,
} from './services/apiService';
import {
  SANDBOX_ADMINS,
  SANDBOX_INQUIRIES,
  SANDBOX_REGISTRATIONS,
  SEED_CERTIFICATES,
  SEED_PROGRAMS,
} from './data/seedData';
import type {
  AdminRecord,
  AffiliationType,
  AuthUser,
  Certificate,
  CertificateStatus,
  Inquiry,
  InquiryStatus,
  Program,
  Registration,
  RegistrationStatus,
} from './types/domain';
import { addYearsIso, formatIndonesianDate, generateRegistrationId } from './utils/crypto';
import { mapAuthError } from './utils/certificateTemplate';
import {
  clearDummyAdminSession,
  DUMMY_ADMIN_CREDENTIALS,
  isDummyAdminIdentifier,
  readDummyAdminSession,
  verifyDummyAdminCredentials,
  writeDummyAdminSession,
} from './utils/dummyAdminAuth';
import { PublicHeader } from './components/PublicHeader';
import {
  AssessorsSection,
  ContactSection,
  HeroSection,
  PartnersSection,
  ServicesSection,
  SiteFooter,
} from './components/PublicSections';
import { CatalogSection } from './components/CatalogSection';
import { VerifyBand, VerifyModal } from './components/VerifyModal';
import { LoginModal, type LoginModalTab } from './components/LoginModal';
import { AdminPanel } from './components/AdminPanel';

function hasAdminQueryParam(): boolean {
  try {
    return new URLSearchParams(window.location.search).get('mode') === 'admin';
  } catch {
    return false;
  }
}

/**
 * Tautan email reset sandi dari Laravel berbentuk
 * /reset-password?token=...&email=... (lihat ResetPasswordNotification).
 * Token tersedia -> modal dibuka langsung pada mode "atur sandi baru".
 */
function isResetPasswordPath(): boolean {
  try {
    return window.location.pathname.replace(/\/+$/, '') === '/reset-password';
  } catch {
    return false;
  }
}

export default function App() {
  // Theme state synced with <html class="dark" data-theme="dark">
  const [theme, setTheme] = useState<'light' | 'dark'>(() =>
    document.documentElement.classList.contains('dark') ? 'dark' : 'light'
  );

  // Auth & View state
  const [user, setUser] = useState<AuthUser | null>(null);
  const [authReady, setAuthReady] = useState(false);
  const [authLoading, setAuthLoading] = useState(false);
  const [authError, setAuthError] = useState('');
  const [authNotice, setAuthNotice] = useState('');

  const isAdmin = user?.role === 'admin';

  // Saat VITE_API_BASE_URL diisi (deploy Laravel), mode sandbox + data seed dummy dimatikan total.
  // Semua tulisan admin/registrasi WAJIB melewati API agar invarian server (harga, status, kuota) berlaku.
  const apiMode = isApiConfigured();

  const readSandboxSession = () => !apiMode && readDummyAdminSession();

  // Sandbox admin requires explicit dummy account + password login (persisted only for this browser tab session)
  const [isSandboxAdmin, setIsSandboxAdmin] = useState<boolean>(() => readSandboxSession());
  const [view, setView] = useState<'public' | 'admin'>(() =>
    readSandboxSession() && hasAdminQueryParam() ? 'admin' : 'public'
  );

  // Tautan reset sandi dari email: /reset-password?token=...&email=...
  const resetLinkParams = useState(() => (isResetPasswordPath() ? readResetPasswordParams() : null))[0];

  // Modals: ?mode=admin membuka LoginModal pada tab Uji Admin; tautan reset membuka mode atur sandi baru.
  const [authModalInitialTab, setAuthModalInitialTab] = useState<LoginModalTab>(() => {
    if (resetLinkParams) return 'reset-confirm';
    if (hasAdminQueryParam() && !readSandboxSession() && !apiMode) return 'admin-test';
    return 'login';
  });
  const [authModalOpen, setAuthModalOpen] = useState<boolean>(
    () => Boolean(resetLinkParams) || (hasAdminQueryParam() && !readSandboxSession())
  );
  const [verifyModalOpen, setVerifyModalOpen] = useState(false);
  const [verifyInitialId, setVerifyInitialId] = useState('');

  // Live API Data (populated when VITE_API_BASE_URL points to Laravel/PHP backend)
  const [apiPrograms, setApiPrograms] = useState<Program[]>([]);
  const [programsError, setProgramsError] = useState('');
  const [myRegistrations, setMyRegistrations] = useState<Registration[]>([]);
  const [liveRegistrations, setLiveRegistrations] = useState<Registration[]>([]);
  const [liveCertificates, setLiveCertificates] = useState<Certificate[]>([]);
  const [liveInquiries, setLiveInquiries] = useState<Inquiry[]>([]);
  const [liveAdmins, setLiveAdmins] = useState<AdminRecord[]>([]);

  // Local / Sandbox Data (active out-of-the-box before Laravel API is connected)
  const [sandboxPrograms, setSandboxPrograms] = useState<Program[]>(SEED_PROGRAMS);
  const [sandboxRegistrations, setSandboxRegistrations] =
    useState<Registration[]>(SANDBOX_REGISTRATIONS);
  const [sandboxCertificates, setSandboxCertificates] =
    useState<Certificate[]>(SEED_CERTIFICATES);
  const [sandboxInquiries, setSandboxInquiries] = useState<Inquiry[]>(SANDBOX_INQUIRIES);
  const [sandboxAdmins, setSandboxAdmins] = useState<AdminRecord[]>(SANDBOX_ADMINS);

  const toggleTheme = () => {
    const next = theme === 'dark' ? 'light' : 'dark';
    setTheme(next);
    if (next === 'dark') {
      document.documentElement.classList.add('dark');
      document.documentElement.setAttribute('data-theme', 'dark');
    } else {
      document.documentElement.classList.remove('dark');
      document.documentElement.removeAttribute('data-theme');
    }
    try {
      localStorage.setItem('dmi_theme', next);
    } catch {
      // ignore storage errors
    }
  };

  // Bootstrap session & public programs on mount
  useEffect(() => {
    let active = true;
    void (async () => {
      try {
        const [sessionUser, remoteResult] = await Promise.all([
          fetchCurrentUser().catch(() => null),
          fetchPrograms()
            .then((list) => ({ list, error: '' }))
            .catch((err: unknown) => ({
              list: [] as Program[],
              error: err instanceof Error ? err.message : String(err),
            })),
        ]);
        if (!active) return;
        setUser(sessionUser);
        if (sessionUser?.role === 'admin') {
          setIsSandboxAdmin(false);
          clearDummyAdminSession();
        }
        if (remoteResult.error) {
          setProgramsError(
            `Katalog program gagal dimuat dari server: ${remoteResult.error}`
          );
        } else {
          setProgramsError('');
          setApiPrograms(remoteResult.list);
        }
      } finally {
        if (active) setAuthReady(true);
      }
    })();
    return () => {
      active = false;
    };
  }, []);

  // Load participant's own registrations when logged in
  useEffect(() => {
    if (!authReady || !user) {
      setMyRegistrations([]);
      return;
    }
    let active = true;
    void fetchMyRegistrations(user.uid)
      .then((list) => {
        if (active) setMyRegistrations(list);
      })
      .catch(() => {
        if (active) setMyRegistrations([]);
      });
    return () => {
      active = false;
    };
  }, [authReady, user]);

  // Admin: muat ulang katalog termasuk program non-aktif (includeInactive),
  // agar menu "Katalog & Batch" tidak kehilangan entri yang dinonaktifkan.
  useEffect(() => {
    if (!authReady || !apiMode || user?.role !== 'admin') return;
    let active = true;
    void fetchPrograms({ includeInactive: true })
      .then((list) => {
        if (!active) return;
        setApiPrograms(list);
        setProgramsError('');
      })
      .catch((err: unknown) => {
        if (!active) return;
        setProgramsError(
          `Katalog program gagal dimuat dari server: ${
            err instanceof Error ? err.message : String(err)
          }`
        );
      });
    return () => {
      active = false;
    };
  }, [authReady, apiMode, user]);

  // Load live admin datasets when authenticated as a real backend admin
  useEffect(() => {
    if (!authReady || !user || user.role !== 'admin') {
      setLiveRegistrations([]);
      setLiveCertificates([]);
      setLiveInquiries([]);
      setLiveAdmins([]);
      return;
    }
    let active = true;
    void Promise.all([
      fetchAllRegistrations().catch(() => []),
      fetchAllCertificates().catch(() => []),
      fetchAllInquiries().catch(() => []),
      fetchAdminAllowlist().catch(() => []),
    ]).then(([regs, certs, inqs, adms]) => {
      if (!active) return;
      setLiveRegistrations(regs);
      setLiveCertificates(certs);
      setLiveInquiries(inqs);
      setLiveAdmins(adms);
    });
    return () => {
      active = false;
    };
  }, [authReady, user]);

  const effectivePrograms = useMemo(() => {
    if (!apiMode) return isSandboxAdmin ? sandboxPrograms : SEED_PROGRAMS;
    // API aktif: server adalah satu-satunya sumber katalog (tanpa seed dummy).
    return apiPrograms;
  }, [apiMode, isSandboxAdmin, sandboxPrograms, apiPrograms]);

  const bnspCount = useMemo(
    () => effectivePrograms.filter((p) => p.active && p.scheme === 'bnsp').length,
    [effectivePrograms]
  );
  const mandiriCount = useMemo(
    () => effectivePrograms.filter((p) => p.active && p.scheme === 'mandiri').length,
    [effectivePrograms]
  );

  // Dummy test admin authentication (requires valid dummy credentials)
  const handleDummyAdminLogin = async (
    identifier: string,
    password: string
  ): Promise<boolean> => {
    setAuthError('');
    setAuthNotice('');
    if (apiMode) {
      setAuthError(
        'Mode Uji Admin dinonaktifkan karena aplikasi terhubung ke backend Laravel. Masuk dengan akun admin yang terdaftar di server.'
      );
      return false;
    }
    const result = verifyDummyAdminCredentials(identifier, password);
    if (!result.ok) {
      setAuthError(result.error || 'Kredensial admin uji tidak valid.');
      return false;
    }
    writeDummyAdminSession(true);
    setIsSandboxAdmin(true);
    setAuthModalOpen(false);
    setView('admin');
    return true;
  };

  // Auth actions (Email & Password via Laravel REST API or local preview fallback)
  const handleEmailLogin = async (email: string, password: string) => {
    setAuthError('');
    setAuthNotice('');

    if (!apiMode && isDummyAdminIdentifier(email)) {
      await handleDummyAdminLogin(email, password);
      return;
    }

    setAuthLoading(true);
    try {
      const signedIn = await loginWithEmail(email, password);
      setUser(signedIn);
      if (signedIn.role === 'admin') {
        setIsSandboxAdmin(false);
        clearDummyAdminSession();
        setAuthModalOpen(false);
        setView('admin');
      } else {
        setAuthNotice('Berhasil masuk ke portal akun peserta.');
      }
    } catch (err) {
      const msg = err instanceof Error ? err.message : String(err);
      setAuthError(mapAuthError(msg));
    } finally {
      setAuthLoading(false);
    }
  };

  const handleEmailRegister = async (displayName: string, email: string, password: string) => {
    setAuthError('');
    setAuthNotice('');
    if (!apiMode && isDummyAdminIdentifier(email)) {
      setAuthError(
        'Alamat ini khusus akun uji admin lokal. Gunakan tab "Uji Admin" untuk masuk ke pratinjau Panel Admin.'
      );
      return;
    }
    setAuthLoading(true);
    try {
      const created = await registerWithEmail(displayName, email, password);
      setUser(created);
      setAuthNotice(
        isApiConfigured() && !created.emailVerified
          ? 'Akun berhasil dibuat. Silakan cek kotak masuk email Anda untuk memverifikasi alamat email.'
          : 'Akun peserta berhasil dibuat dan siap digunakan.'
      );
    } catch (err) {
      const msg = err instanceof Error ? err.message : String(err);
      setAuthError(mapAuthError(msg));
    } finally {
      setAuthLoading(false);
    }
  };

  const handlePasswordReset = async (email: string): Promise<boolean> => {
    setAuthError('');
    setAuthNotice('');
    if (!apiMode && isDummyAdminIdentifier(email)) {
      setAuthError(
        'Akun uji admin bersifat lokal. Gunakan kata sandi uji yang tertera pada tab "Uji Admin".'
      );
      return false;
    }
    setAuthLoading(true);
    try {
      await requestPasswordReset(email);
      setAuthNotice(
        isApiConfigured()
          ? `Tautan reset kata sandi telah dikirim ke ${email}. Periksa kotak masuk atau folder spam.`
          : `Permintaan reset sandi dicatat untuk ${email}. Sambungkan endpoint Laravel (/api/auth/forgot-password) untuk pengiriman email.`
      );
      return true;
    } catch (err) {
      const msg = err instanceof Error ? err.message : String(err);
      setAuthError(mapAuthError(msg));
      return false;
    } finally {
      setAuthLoading(false);
    }
  };

  const handleConfirmPasswordReset = async (input: {
    token: string;
    email: string;
    password: string;
  }): Promise<boolean> => {
    setAuthError('');
    setAuthNotice('');
    setAuthLoading(true);
    try {
      await confirmPasswordReset(input);
      setAuthNotice(
        'Kata sandi berhasil diperbarui. Silakan masuk dengan kata sandi baru Anda.'
      );
      // Bersihkan token dari address bar agar tidak tersimpan di riwayat browser.
      try {
        window.history.replaceState({}, '', window.location.pathname === '/reset-password' ? '/' : window.location.pathname);
      } catch {
        // abaikan kegagalan history API
      }
      return true;
    } catch (err) {
      const msg = err instanceof Error ? err.message : String(err);
      setAuthError(msg || 'Tautan reset tidak valid atau sudah kedaluwarsa.');
      return false;
    } finally {
      setAuthLoading(false);
    }
  };

  const handleResendVerification = async () => {
    setAuthError('');
    setAuthNotice('');
    try {
      await resendEmailVerification();
      setAuthNotice('Tautan verifikasi email baru telah dikirim. Periksa kotak masuk Anda.');
    } catch (err) {
      const msg = err instanceof Error ? err.message : String(err);
      setAuthError(mapAuthError(msg));
    }
  };

  const handleRefreshVerification = async () => {
    setAuthError('');
    setAuthNotice('');
    try {
      const refreshed = await fetchCurrentUser();
      if (refreshed) {
        setUser(refreshed);
        if (refreshed.emailVerified) {
          setAuthNotice('Email Anda telah terverifikasi.');
        } else {
          setAuthError(
            'Status verifikasi belum terdeteksi. Pastikan Anda telah mengklik tautan pada email lalu coba lagi.'
          );
        }
      }
    } catch {
      setAuthError('Gagal memeriksa status verifikasi email.');
    }
  };

  const handleLogout = async () => {
    if (user) {
      await logoutSession();
      setUser(null);
    }
    clearDummyAdminSession();
    setIsSandboxAdmin(false);
    setView('public');
    setAuthModalOpen(false);
  };

  const decrementBatchSeat = (programId: string, batchIndex: number) => {
    const updateList = (prev: Program[]) =>
      prev.map((prog) => {
        if (prog.id !== programId || !prog.batches.length) return prog;
        const safeIdx = prog.batches[batchIndex] ? batchIndex : 0;
        return {
          ...prog,
          batches: prog.batches.map((b, i) =>
            i === safeIdx ? { ...b, seats: Math.max(0, b.seats - 1) } : b
          ),
        };
      });
    setSandboxPrograms(updateList);
    setApiPrograms((prev) => (prev.length > 0 ? updateList(prev) : prev));
  };

  // Public registration handler
  const handlePublicRegister = async (input: {
    program: Program;
    batchIndex: number;
    name: string;
    email: string;
    phone: string;
    affiliation: AffiliationType;
  }): Promise<Registration> => {
    const batch = input.program.batches[input.batchIndex] ||
      input.program.batches[0] || {
        label: 'Jadwal Menyusul',
        mode: 'Teori online + uji tatap muka',
        place: 'Lab TUK Bantargebang',
        seats: 10,
      };

    if (!apiMode && isSandboxAdmin) {
      const nowIso = new Date().toISOString();
      const rec: Registration = {
        regCode: generateRegistrationId(input.program.regCode),
        userId: '',
        programId: input.program.id,
        programTitle: input.program.title,
        scheme: input.program.scheme,
        batchLabel: batch.label,
        batchPlace: batch.place,
        name: input.name,
        email: input.email,
        phone: input.phone,
        affiliation: input.affiliation,
        totalPrice: input.program.price,
        status: 'pending',
        adminNote: '',
        createdAt: nowIso,
        updatedAt: nowIso,
      };
      setSandboxRegistrations((prev) => [rec, ...prev]);
      decrementBatchSeat(input.program.id, input.batchIndex);
      return rec;
    }

    const uid = user ? user.uid : '';
    const rec = await createRegistration({ ...input, userId: uid });
    setSandboxRegistrations((prev) => [rec, ...prev]);
    if (uid) {
      setMyRegistrations((prev) => [rec, ...prev]);
    }
    decrementBatchSeat(input.program.id, input.batchIndex);
    return rec;
  };

  // Public contact inquiry handler
  const handlePublicInquiry = async (input: {
    name: string;
    email: string;
    topic: string;
    message: string;
  }): Promise<void> => {
    if (!apiMode && isSandboxAdmin) {
      const nowIso = new Date().toISOString();
      setSandboxInquiries((prev) => [
        {
          id: `inq_sb_${Date.now()}`,
          ...input,
          status: 'new',
          createdAt: nowIso,
          updatedAt: nowIso,
        },
        ...prev,
      ]);
      return;
    }
    const saved = await createInquiry(input);
    setSandboxInquiries((prev) => [saved, ...prev]);
  };

  // Public certificate verification lookup (Laravel API -> Local/Seed fallback)
  const handleLookupCertificate = async (certId: string): Promise<Certificate | null> => {
    const clean = certId.trim().toUpperCase();

    if (apiMode) {
      // API aktif: registry server adalah sumber kebenaran tunggal.
      try {
        return await lookupCertificateById(clean);
      } catch {
        return null;
      }
    }

    const localHit = sandboxCertificates.find((c) => c.certId.toUpperCase() === clean);
    if (isSandboxAdmin && localHit) return localHit;

    try {
      const remoteHit = await lookupCertificateById(clean);
      if (remoteHit) return remoteHit;
    } catch {
      // Fallback ke registry seed lokal hanya saat API belum dikonfigurasi.
    }
    return localHit || null;
  };

  const openVerify = (presetId?: string) => {
    setVerifyInitialId(presetId || '');
    setVerifyModalOpen(true);
  };

  const openAuthModal = (tab: LoginModalTab = 'login') => {
    setAuthModalInitialTab(tab);
    setAuthModalOpen(true);
  };

  const adminMode: 'live' | 'sandbox' = apiMode
    ? 'live'
    : isAdmin && !isSandboxAdmin
      ? 'live'
      : 'sandbox';

  // Render Admin Workspace if active & authenticated (Laravel admin OR dummy sandbox session)
  if (view === 'admin' && (isAdmin || isSandboxAdmin)) {
    const displayedAdmins: AdminRecord[] =
      adminMode === 'live' ? liveAdmins : sandboxAdmins;

    const displayedCertificates =
      adminMode === 'live'
        ? apiMode
          ? liveCertificates
          : [
              ...liveCertificates,
              ...SEED_CERTIFICATES.filter(
                (seed) => !liveCertificates.some((live) => live.certId === seed.certId)
              ),
            ]
        : sandboxCertificates;

    return (
      <>
        <AdminPanel
          mode={adminMode}
          theme={theme}
          onToggleTheme={toggleTheme}
          adminEmail={
            adminMode === 'live'
              ? user?.email || 'admin@dharmasagi.id'
              : DUMMY_ADMIN_CREDENTIALS.email
          }
          adminUid={user?.uid || 'dummy-admin-tuk'}
          programs={effectivePrograms}
          programsSynced={apiPrograms.length > 0}
          registrations={adminMode === 'live' ? liveRegistrations : sandboxRegistrations}
          certificates={displayedCertificates}
          inquiries={adminMode === 'live' ? liveInquiries : sandboxInquiries}
          admins={displayedAdmins}
          onExitAdmin={() => setView('public')}
          onLogout={handleLogout}
          onOpenPublicVerify={(certId) => {
            setView('public');
            openVerify(certId);
          }}
          onUpdateRegistration={async (regCode, status, adminNote) => {
            if (adminMode === 'live') {
              await updateRegistrationByAdmin(regCode, status, adminNote);
              setLiveRegistrations((prev) =>
                prev.map((r) =>
                  r.regCode === regCode
                    ? { ...r, status, adminNote, updatedAt: new Date().toISOString() }
                    : r
                )
              );
            } else {
              setSandboxRegistrations((prev) =>
                prev.map((r) =>
                  r.regCode === regCode
                    ? { ...r, status, adminNote, updatedAt: new Date().toISOString() }
                    : r
                )
              );
            }
          }}
          onSaveProgram={async (program, isNew) => {
            if (adminMode === 'live') {
              const saved = await saveProgramToApi(program, isNew);
              setApiPrograms((prev) =>
                isNew
                  ? [saved, ...prev.filter((p) => p.id !== saved.id)]
                  : prev.map((p) => (p.id === saved.id ? saved : p))
              );
            } else {
              setSandboxPrograms((prev) =>
                isNew
                  ? [program, ...prev]
                  : prev.map((p) => (p.id === program.id ? program : p))
              );
            }
          }}
          onDeleteProgram={async (programId) => {
            if (adminMode === 'live') {
              await deleteProgramFromApi(programId);
              setApiPrograms((prev) => prev.filter((p) => p.id !== programId));
            } else {
              setSandboxPrograms((prev) => prev.filter((p) => p.id !== programId));
            }
          }}
          onSeedPrograms={async () => {
            // Di produksi, katalog diisi `php artisan db:seed --class=ProgramsSeeder` (server-side).
            if (apiMode) {
              throw new Error(
                'Seed katalog dinonaktifkan di mode API. Jalankan `php artisan db:seed --class=ProgramsSeeder` di server.'
              );
            }
            const seeded: Program[] = [];
            for (const p of SEED_PROGRAMS) {
              seeded.push(await saveProgramToApi(p, true));
            }
            setApiPrograms(seeded);
          }}
          onIssueCertificate={async (input) => {
            if (adminMode === 'live') {
              if (!user) {
                throw new Error('Sesi admin tidak ditemukan. Silakan masuk kembali.');
              }
              const created = await issueCertificate({ ...input, issuedByUid: user.uid });
              setLiveCertificates((prev) => [
                created,
                ...prev.filter((c) => c.certId !== created.certId),
              ]);
              return created;
            }
            const issuedCert: Certificate = {
              certId: input.certId.trim().toUpperCase(),
              holder: input.holder.trim(),
              scheme: input.scheme.trim(),
              unitGroup: input.unitGroup.trim(),
              issued: input.issued.trim(),
              issuedLabel: formatIndonesianDate(input.issued),
              validLabel: formatIndonesianDate(addYearsIso(input.issued, 3)),
              assessor: input.assessor.trim(),
              regBnsp: input.regBnsp.trim(),
              tuk: 'TUK-2121-067 - PT Dharma Masagi Indonesia',
              lsp: 'LSP Media Informatika (BNSP-LSP-2121-ID)',
              status: 'active',
              issuedByUid: 'dummy-admin-tuk',
              createdAt: new Date().toISOString(),
              updatedAt: new Date().toISOString(),
            };
            setSandboxCertificates((prev) => [
              issuedCert,
              ...prev.filter((c) => c.certId !== issuedCert.certId),
            ]);
            return issuedCert;
          }}
          onToggleCertificateStatus={async (certId, nextStatus: CertificateStatus) => {
            if (adminMode === 'live') {
              await updateCertificateStatus(certId, nextStatus);
              setLiveCertificates((prev) =>
                prev.map((c) => (c.certId === certId ? { ...c, status: nextStatus } : c))
              );
            } else {
              setSandboxCertificates((prev) =>
                prev.map((c) => (c.certId === certId ? { ...c, status: nextStatus } : c))
              );
            }
          }}
          onUpdateInquiryStatus={async (id, status: InquiryStatus) => {
            if (adminMode === 'live') {
              await updateInquiryStatus(id, status);
              setLiveInquiries((prev) =>
                prev.map((i) =>
                  i.id === id ? { ...i, status, updatedAt: new Date().toISOString() } : i
                )
              );
            } else {
              setSandboxInquiries((prev) =>
                prev.map((i) =>
                  i.id === id ? { ...i, status, updatedAt: new Date().toISOString() } : i
                )
              );
            }
          }}
          onAddAdmin={async (input) => {
            if (adminMode === 'live') {
              if (!user) {
                throw new Error('Sesi admin tidak ditemukan. Silakan masuk kembali.');
              }
              const added = await addAdminRecord({
                ...input,
                addedBy: user.email || user.uid,
              });
              setLiveAdmins((prev) => [...prev, added]);
            } else {
              setSandboxAdmins((prev) => [
                ...prev,
                {
                  ...input,
                  addedBy: DUMMY_ADMIN_CREDENTIALS.email,
                  createdAt: new Date().toISOString(),
                },
              ]);
            }
          }}
          onRemoveAdmin={async (uid) => {
            if (adminMode === 'live') {
              await removeAdminRecord(uid);
              setLiveAdmins((prev) => prev.filter((a) => a.uid !== uid));
            } else {
              setSandboxAdmins((prev) => prev.filter((a) => a.uid !== uid));
            }
          }}
        />
        <VerifyModal
          open={verifyModalOpen}
          initialId={verifyInitialId}
          onClose={() => setVerifyModalOpen(false)}
          onLookupCertificate={handleLookupCertificate}
        />
      </>
    );
  }

  return (
    <div className="min-h-screen bg-[#F5F0E6] dark:bg-[#0A1628] text-[#0E1F38] dark:text-[#F4EFE6]">
      <a
        href="#tentang"
        className="sr-only focus:not-sr-only focus:fixed focus:top-2 focus:left-2 focus:z-50 focus:px-4 focus:py-2 focus:rounded-lg focus:bg-[#E05A1E] focus:text-white focus:text-sm"
      >
        Lewati ke konten utama
      </a>

      <PublicHeader
        theme={theme}
        onToggleTheme={toggleTheme}
        userEmail={user?.email || null}
        userName={user?.displayName || null}
        isAdmin={isAdmin}
        isSandboxAdmin={isSandboxAdmin}
        onOpenAuth={() => openAuthModal('login')}
        onEnterAdmin={() => setView('admin')}
      />

      <main>
        {programsError && (
          <div
            role="alert"
            data-testid="catalog-error-banner"
            className="max-w-[1160px] mx-auto mt-4 px-5"
          >
            <div className="p-3.5 rounded-lg bg-red-50 dark:bg-red-950/40 border border-red-200 dark:border-red-800 text-xs text-red-700 dark:text-red-300 leading-relaxed">
              {programsError}
            </div>
          </div>
        )}
        <HeroSection
          bnspCount={bnspCount}
          mandiriCount={mandiriCount}
          onOpenVerify={() => openVerify()}
        />
        <ServicesSection />
        <CatalogSection
          programs={effectivePrograms}
          defaultName={user?.displayName || ''}
          defaultEmail={user?.email || ''}
          onOpenVerify={() => openVerify()}
          onRegister={handlePublicRegister}
        />
        <VerifyBand onOpenVerify={openVerify} />
        <PartnersSection />
        <AssessorsSection />
        <ContactSection onSubmitInquiry={handlePublicInquiry} />
      </main>

      <SiteFooter
        onOpenVerify={() => openVerify()}
        onOpenAuth={() => openAuthModal('login')}
      />

      <VerifyModal
        open={verifyModalOpen}
        initialId={verifyInitialId}
        onClose={() => setVerifyModalOpen(false)}
        onLookupCertificate={handleLookupCertificate}
      />

      <LoginModal
        open={authModalOpen}
        initialTab={authModalInitialTab}
        user={user}
        isAdmin={isAdmin}
        isSandboxAdmin={isSandboxAdmin}
        authLoading={authLoading}
        authError={authError}
        authNotice={authNotice}
        myRegistrations={myRegistrations}
        onClose={() => setAuthModalOpen(false)}
        onEmailLogin={handleEmailLogin}
        onEmailRegister={handleEmailRegister}
        onPasswordReset={handlePasswordReset}
        onConfirmPasswordReset={handleConfirmPasswordReset}
        resetTokenFromLink={resetLinkParams?.token || ''}
        emailFromLink={resetLinkParams?.email || ''}
        onResendVerification={handleResendVerification}
        onRefreshVerification={handleRefreshVerification}
        onClearAuthFeedback={() => {
          setAuthError('');
          setAuthNotice('');
        }}
        onLogout={handleLogout}
        onEnterAdmin={() => setView('admin')}
        onDummyAdminLogin={handleDummyAdminLogin}
        onCancelRegistration={async (regCode) => {
          await cancelOwnRegistration(regCode);
          const nowIso = new Date().toISOString();
          setMyRegistrations((prev) =>
            prev.map((r) =>
              r.regCode === regCode ? { ...r, status: 'cancelled', updatedAt: nowIso } : r
            )
          );
          setSandboxRegistrations((prev) =>
            prev.map((r) =>
              r.regCode === regCode ? { ...r, status: 'cancelled', updatedAt: nowIso } : r
            )
          );
        }}
      />
    </div>
  );
}
