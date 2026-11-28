import React from 'react';
import { ShieldAlert, RotateCcw } from 'lucide-react';

interface State {
  hasError: boolean;
  message: string;
}

export class ErrorBoundary extends React.Component<{ children: React.ReactNode }, State> {
  state: State = { hasError: false, message: '' };

  static getDerivedStateFromError(error: Error): State {
    let message = 'Terjadi gangguan pada aplikasi. Silakan muat ulang halaman.';
    try {
      const parsed = JSON.parse(error.message);
      if (parsed && typeof parsed.error === 'string') {
        if (parsed.error.toLowerCase().includes('permission')) {
          message = 'Akses ditolak oleh aturan keamanan data. Pastikan Anda masuk dengan akun yang berwenang.';
        } else {
          message = `Gangguan sinkronisasi data: ${parsed.error}`;
        }
      }
    } catch {
      if (error.message) {
        message = error.message;
      }
    }
    return { hasError: true, message };
  }

  componentDidCatch(error: Error): void {
    console.error('Application ErrorBoundary caught:', error);
  }

  render() {
    if (this.state.hasError) {
      return (
        <div className="min-h-screen bg-[#F5F0E6] dark:bg-[#0A1628] text-[#0E1F38] dark:text-[#F4EFE6] flex items-center justify-center p-6">
          <div className="max-w-md w-full bg-[#FDFBF7] dark:bg-[#11223D] border border-[#DFD5C3] dark:border-[#1F365B] rounded-xl p-6 shadow-sm">
            <div className="w-10 h-10 rounded-lg bg-[#FBF0E6] dark:bg-[#F27435]/12 border border-[#ECC3A8] dark:border-[#F27435]/35 flex items-center justify-center text-[#B84310] dark:text-[#F5935A] mb-4">
              <ShieldAlert className="w-5 h-5" />
            </div>
            <h1 className="text-lg font-semibold text-[#0E1F38] dark:text-[#F4EFE6] mb-2">
              Terjadi Kendala Teknis
            </h1>
            <p className="text-sm text-[#3E4F69] dark:text-[#C7BFAF] leading-relaxed mb-5">
              {this.state.message}
            </p>
            <button
              type="button"
              onClick={() => window.location.reload()}
              className="inline-flex items-center gap-2 px-4 py-2.5 rounded-lg bg-[#E05A1E] dark:bg-[#F27435] text-white dark:text-[#0A1628] text-sm font-semibold hover:bg-[#C94B14] dark:hover:bg-[#FF8A4F] transition-colors cursor-pointer"
            >
              <RotateCcw className="w-4 h-4" />
              Muat Ulang Halaman
            </button>
          </div>
        </div>
      );
    }
    return this.props.children;
  }
}
