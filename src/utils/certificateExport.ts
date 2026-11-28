import { DMI_BRAND_MARK } from '../data/brandAssets';
import type { Certificate } from '../types/domain';
import {
  buildCertificateModel,
  CERTIFICATE_PREVIEW_TIERS,
  estimateDataUrlBytes,
  formatPreviewSizeKb,
  MAX_CERTIFICATE_PREVIEW_BYTES,
  sanitizeCertificateFilename,
  type CertificateDocumentModel,
} from './certificateTemplate';

let cachedBrandImagePromise: Promise<HTMLImageElement | null> | null = null;

function loadBrandMarkImage(): Promise<HTMLImageElement | null> {
  if (!cachedBrandImagePromise) {
    cachedBrandImagePromise = new Promise((resolve) => {
      const img = new Image();
      img.crossOrigin = 'anonymous';
      img.onload = () => resolve(img);
      img.onerror = () => resolve(null);
      img.src = DMI_BRAND_MARK;
    });
  }
  return cachedBrandImagePromise;
}

function imageToPngDataUrl(img: HTMLImageElement): string | null {
  try {
    const c = document.createElement('canvas');
    c.width = img.naturalWidth || img.width;
    c.height = img.naturalHeight || img.height;
    const ctx = c.getContext('2d');
    if (!ctx) return null;
    ctx.drawImage(img, 0, 0);
    return c.toDataURL('image/png');
  } catch {
    return null;
  }
}

function drawRoundedRect(
  ctx: CanvasRenderingContext2D,
  x: number,
  y: number,
  w: number,
  h: number,
  r: number
) {
  ctx.beginPath();
  ctx.moveTo(x + r, y);
  ctx.lineTo(x + w - r, y);
  ctx.quadraticCurveTo(x + w, y, x + w, y + r);
  ctx.lineTo(x + w, y + h - r);
  ctx.quadraticCurveTo(x + w, y + h, x + w - r, y + h);
  ctx.lineTo(x + r, y + h);
  ctx.quadraticCurveTo(x, y + h, x, y + h - r);
  ctx.lineTo(x, y + r);
  ctx.quadraticCurveTo(x, y, x + r, y);
  ctx.closePath();
}

function drawCenteredWrappedText(
  ctx: CanvasRenderingContext2D,
  text: string,
  cx: number,
  startY: number,
  maxWidth: number,
  lineHeight: number
): number {
  const words = text.split(/\s+/);
  const lines: string[] = [];
  let current = '';

  for (const word of words) {
    const candidate = current ? `${current} ${word}` : word;
    if (ctx.measureText(candidate).width > maxWidth && current) {
      lines.push(current);
      current = word;
    } else {
      current = candidate;
    }
  }
  if (current) lines.push(current);

  lines.forEach((line, idx) => {
    ctx.fillText(line, cx, startY + idx * lineHeight);
  });

  return startY + lines.length * lineHeight;
}

export interface RenderedWebpCertificate {
  dataUrl: string;
  mimeType: 'image/webp' | 'image/png';
  sizeKb: number;
  bytes: number;
  width: number;
  height: number;
}

const LOGICAL_W = 1400;
const LOGICAL_H = 990;

function paintCertificateCanvas(
  canvas: HTMLCanvasElement,
  model: CertificateDocumentModel,
  brandImg: HTMLImageElement | null
): void {
  const ctx = canvas.getContext('2d');
  if (!ctx) {
    throw new Error('Canvas 2D context unavailable');
  }

  const W = LOGICAL_W;
  const H = LOGICAL_H;

  ctx.save();
  ctx.scale(canvas.width / W, canvas.height / H);

  // 1. Flat warm-sand archival paper base (maximizes WebP flat-block compression efficiency)
  ctx.fillStyle = '#FDFBF7';
  ctx.fillRect(0, 0, W, H);

  // Crisp subtle inner paper mat (solid fill, zero noisy gradient banding)
  ctx.fillStyle = '#F9F5EC';
  ctx.fillRect(36, 36, W - 72, H - 72);
  ctx.fillStyle = '#FDFBF7';
  ctx.fillRect(52, 52, W - 104, H - 104);

  // Faint geometric watermark seal in background
  ctx.save();
  ctx.strokeStyle = 'rgba(224, 90, 30, 0.055)';
  ctx.lineWidth = 2;
  ctx.beginPath();
  ctx.arc(W / 2, H / 2 + 20, 236, 0, Math.PI * 2);
  ctx.stroke();
  ctx.beginPath();
  ctx.arc(W / 2, H / 2 + 20, 208, 0, Math.PI * 2);
  ctx.stroke();
  ctx.restore();

  // 2. Crisp double institutional border (Navy + Tangerine hairline)
  ctx.strokeStyle = '#0E1F38';
  ctx.lineWidth = 5;
  ctx.strokeRect(36, 36, W - 72, H - 72);

  ctx.strokeStyle = '#E05A1E';
  ctx.lineWidth = 1.5;
  ctx.strokeRect(52, 52, W - 104, H - 104);

  // Subtle geometric corner accents
  ctx.fillStyle = '#0E1F38';
  const corners: [number, number][] = [
    [36, 36],
    [W - 56, 36],
    [36, H - 56],
    [W - 56, H - 56],
  ];
  for (const [cx, cy] of corners) {
    ctx.fillRect(cx, cy, 20, 20);
  }
  ctx.fillStyle = '#E05A1E';
  for (const [cx, cy] of corners) {
    ctx.fillRect(cx + 5, cy + 5, 10, 10);
  }

  // Top navy accent bar inside frame
  ctx.fillStyle = '#0E1F38';
  ctx.fillRect(52, 52, W - 104, 10);

  // 3. Institutional Header Row
  const headerY = 92;
  let textLeftX = 92;

  if (brandImg) {
    const logoH = 62;
    const logoW = (brandImg.naturalWidth / Math.max(1, brandImg.naturalHeight)) * logoH;
    ctx.drawImage(brandImg, 92, headerY, logoW, logoH);
    textLeftX = 92 + logoW + 20;
  }

  ctx.textAlign = 'left';
  ctx.textBaseline = 'top';
  ctx.fillStyle = '#0E1F38';
  ctx.font = '700 22px "Plus Jakarta Sans", Inter, system-ui, sans-serif';
  ctx.fillText(model.institutionName, textLeftX, headerY + 4);

  ctx.fillStyle = '#B84310';
  ctx.font = '600 13px "JetBrains Mono", ui-monospace, monospace';
  ctx.fillText(model.tukLine.toUpperCase(), textLeftX, headerY + 32);

  ctx.fillStyle = '#3E4F69';
  ctx.font = '500 12.5px "Plus Jakarta Sans", Inter, system-ui, sans-serif';
  ctx.fillText(`Induk Sertifikasi: ${model.lspLine}`, textLeftX, headerY + 51);

  // Top-right Certificate ID & Status box
  const badgeW = 310;
  const badgeH = 66;
  const badgeX = W - 92 - badgeW;
  drawRoundedRect(ctx, badgeX, headerY, badgeW, badgeH, 10);
  ctx.fillStyle = model.isRevoked ? '#FEF2F2' : '#FBF0E6';
  ctx.fill();
  ctx.strokeStyle = model.isRevoked ? '#FCA5A5' : '#ECC3A8';
  ctx.lineWidth = 1.5;
  ctx.stroke();

  ctx.textAlign = 'right';
  ctx.fillStyle = model.isRevoked ? '#B91C1C' : '#B84310';
  ctx.font = '700 11px "JetBrains Mono", ui-monospace, monospace';
  ctx.fillText(
    model.isRevoked ? 'STATUS: DICABUT (REVOKED)' : 'NOMOR SERTIFIKAT RESMI',
    badgeX + badgeW - 18,
    headerY + 14
  );
  ctx.fillStyle = '#0E1F38';
  ctx.font = '700 17px "JetBrains Mono", ui-monospace, monospace';
  ctx.fillText(model.certId, badgeX + badgeW - 18, headerY + 34);

  // Divider under header
  ctx.strokeStyle = '#DFD5C3';
  ctx.lineWidth = 1.5;
  ctx.beginPath();
  ctx.moveTo(92, 182);
  ctx.lineTo(W - 92, 182);
  ctx.stroke();

  // 4. Ceremonial Title & Recipient
  ctx.textAlign = 'center';
  ctx.fillStyle = '#B84310';
  ctx.font = '700 13px "JetBrains Mono", ui-monospace, monospace';
  ctx.fillText('PENGAKUAN KOMPETENSI PROFESI · SKKNI', W / 2, 214);

  ctx.fillStyle = '#0E1F38';
  ctx.font = '800 44px "Plus Jakarta Sans", Georgia, serif';
  ctx.fillText(model.documentTitle, W / 2, 244);

  // Accent rule below title (Tangerine pop)
  ctx.fillStyle = '#E05A1E';
  ctx.fillRect(W / 2 - 58, 304, 116, 4);

  ctx.fillStyle = '#42526B';
  ctx.font = '400 17px "Plus Jakarta Sans", Inter, system-ui, sans-serif';
  drawCenteredWrappedText(ctx, model.documentSubtitle, W / 2, 328, 920, 26);

  // Recipient Name
  const nameFontSize = model.holder.length > 34 ? 36 : 44;
  ctx.fillStyle = '#0F203C';
  ctx.font = `700 ${nameFontSize}px Georgia, "Times New Roman", serif`;
  ctx.fillText(model.holder, W / 2, 404);

  // Subtle sand hairline under name
  const nameWidth = Math.min(720, Math.max(340, ctx.measureText(model.holder).width + 64));
  ctx.strokeStyle = '#CFC3AE';
  ctx.lineWidth = 1.5;
  ctx.beginPath();
  ctx.moveTo(W / 2 - nameWidth / 2, 464);
  ctx.lineTo(W / 2 + nameWidth / 2, 464);
  ctx.stroke();

  // 5. Competency Scheme Panel (Warm Sand tint)
  const panelW = 1040;
  const panelH = 128;
  const panelX = (W - panelW) / 2;
  const panelY = 492;
  drawRoundedRect(ctx, panelX, panelY, panelW, panelH, 14);
  ctx.fillStyle = '#F6F2EA';
  ctx.fill();
  ctx.strokeStyle = '#E2D9C8';
  ctx.lineWidth = 1.5;
  ctx.stroke();

  ctx.fillStyle = '#647082';
  ctx.font = '600 12px "JetBrains Mono", ui-monospace, monospace';
  ctx.fillText('DINYATAKAN KOMPETEN PADA SKEMA SERTIFIKASI OKUPASI', W / 2, panelY + 20);

  ctx.fillStyle = '#0F203C';
  ctx.font = '700 28px "Plus Jakarta Sans", Inter, system-ui, sans-serif';
  ctx.fillText(model.scheme, W / 2, panelY + 46);

  // 3-column metadata inside scheme panel
  const metaY = panelY + 92;
  ctx.font = '600 13.5px "JetBrains Mono", ui-monospace, monospace';
  ctx.fillStyle = '#C84B0E';
  ctx.fillText(
    `Grup Unit: ${model.unitGroup}   ·   Berlaku: ${model.validityRange}   ·   Reg. Asesor: ${model.regBnsp}`,
    W / 2,
    metaY
  );

  // 6. Dual Signatures + Central Institutional Seal
  const sigTopY = 668;
  const leftSigX = 330;
  const rightSigX = W - 330;

  // Date above right signature
  ctx.textAlign = 'center';
  ctx.fillStyle = '#475569';
  ctx.font = '500 14px "Plus Jakarta Sans", Inter, system-ui, sans-serif';
  ctx.fillText(model.cityAndDate, rightSigX, sigTopY - 12);

  // Left signature role
  ctx.fillStyle = '#475569';
  ctx.font = '600 13px "Plus Jakarta Sans", Inter, system-ui, sans-serif';
  ctx.fillText('Penanggung Jawab TUK-2121-067', leftSigX, sigTopY + 14);
  ctx.fillText('Asesor Kompetensi Penguji', rightSigX, sigTopY + 14);

  // Stylized signature stroke hints (clean vector curves)
  ctx.save();
  ctx.strokeStyle = '#1E3A5F';
  ctx.lineWidth = 2;
  ctx.lineCap = 'round';
  ctx.beginPath();
  ctx.moveTo(leftSigX - 68, sigTopY + 76);
  ctx.bezierCurveTo(leftSigX - 42, sigTopY + 40, leftSigX - 18, sigTopY + 92, leftSigX + 12, sigTopY + 56);
  ctx.bezierCurveTo(leftSigX + 28, sigTopY + 42, leftSigX + 46, sigTopY + 80, leftSigX + 74, sigTopY + 68);
  ctx.stroke();

  ctx.beginPath();
  ctx.moveTo(rightSigX - 64, sigTopY + 74);
  ctx.bezierCurveTo(rightSigX - 30, sigTopY + 46, rightSigX - 6, sigTopY + 84, rightSigX + 24, sigTopY + 54);
  ctx.bezierCurveTo(rightSigX + 42, sigTopY + 42, rightSigX + 52, sigTopY + 78, rightSigX + 72, sigTopY + 66);
  ctx.stroke();
  ctx.restore();

  // Signature underlines
  ctx.strokeStyle = '#CFC3AE';
  ctx.lineWidth = 1.25;
  ctx.beginPath();
  ctx.moveTo(leftSigX - 145, sigTopY + 94);
  ctx.lineTo(leftSigX + 145, sigTopY + 94);
  ctx.moveTo(rightSigX - 145, sigTopY + 94);
  ctx.lineTo(rightSigX + 145, sigTopY + 94);
  ctx.stroke();

  // Signer names & titles
  ctx.fillStyle = '#0F203C';
  ctx.font = '700 15.5px "Plus Jakarta Sans", Inter, system-ui, sans-serif';
  ctx.fillText(model.directorName, leftSigX, sigTopY + 104);
  ctx.fillText(model.assessor, rightSigX, sigTopY + 104);

  ctx.fillStyle = '#647082';
  ctx.font = '500 12.5px "Plus Jakarta Sans", Inter, system-ui, sans-serif';
  ctx.fillText('Direktur Utama · PT Dharma Masagi Indonesia', leftSigX, sigTopY + 127);
  ctx.fillText(`No. Reg. BNSP: ${model.regBnsp}`, rightSigX, sigTopY + 127);

  // Center Official Seal Emblem (Navy + Tangerine)
  const sealX = W / 2;
  const sealY = sigTopY + 72;
  ctx.save();
  ctx.strokeStyle = model.isRevoked ? '#DC2626' : '#E86320';
  ctx.lineWidth = 2.5;
  ctx.beginPath();
  ctx.arc(sealX, sealY, 54, 0, Math.PI * 2);
  ctx.stroke();

  ctx.lineWidth = 1.2;
  ctx.setLineDash([4, 3]);
  ctx.beginPath();
  ctx.arc(sealX, sealY, 46, 0, Math.PI * 2);
  ctx.stroke();
  ctx.setLineDash([]);

  ctx.fillStyle = model.isRevoked ? '#DC2626' : '#0F203C';
  ctx.font = '700 10.5px "JetBrains Mono", ui-monospace, monospace';
  ctx.fillText('TUK-2121-067', sealX, sealY - 22);
  ctx.fillStyle = model.isRevoked ? '#DC2626' : '#C84B0E';
  ctx.font = '800 11px "JetBrains Mono", ui-monospace, monospace';
  ctx.fillText(model.isRevoked ? 'DICABUT' : 'TERVERIFIKASI', sealX, sealY - 4);
  ctx.fillStyle = '#42526B';
  ctx.font = '600 9.5px "JetBrains Mono", ui-monospace, monospace';
  ctx.fillText('SHA-256 SEAL', sealX, sealY + 16);
  ctx.restore();

  // 7. Bottom Cryptographic Verification Strip (Deep Navy + Tangerine label + Sand text)
  const stripY = H - 122;
  drawRoundedRect(ctx, 88, stripY, W - 176, 48, 8);
  ctx.fillStyle = '#0E1F38';
  ctx.fill();

  ctx.textAlign = 'left';
  ctx.fillStyle = '#F5935A';
  ctx.font = '700 11px "JetBrains Mono", ui-monospace, monospace';
  ctx.fillText('CAP INTEGRITAS SHA-256', 108, stripY + 10);

  ctx.fillStyle = '#F4EFE6';
  ctx.font = '500 12.5px "JetBrains Mono", ui-monospace, monospace';
  ctx.fillText(model.groupedDigest, 108, stripY + 26);

  ctx.textAlign = 'right';
  ctx.fillStyle = '#C7BFAF';
  ctx.font = '600 10.5px "JetBrains Mono", ui-monospace, monospace';
  ctx.fillText('FORMAT WEBP · VALIDASI RESMI DHARMA MASAGI', W - 108, stripY + 18);

  // 8. Revoked Watermark Overlay if applicable
  if (model.isRevoked) {
    ctx.save();
    ctx.translate(W / 2, H / 2);
    ctx.rotate(-Math.PI / 10);
    drawRoundedRect(ctx, -310, -56, 620, 112, 14);
    ctx.fillStyle = 'rgba(220, 38, 38, 0.12)';
    ctx.fill();
    ctx.strokeStyle = 'rgba(220, 38, 38, 0.78)';
    ctx.lineWidth = 5;
    ctx.stroke();

    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillStyle = 'rgba(185, 28, 28, 0.88)';
    ctx.font = '800 54px "Plus Jakarta Sans", Inter, sans-serif';
    ctx.fillText('DICABUT / REVOKED', 0, 2);
    ctx.restore();
  }

  ctx.restore();
}

/**
 * Renders a crisp A4-landscape official certificate preview encoded as lightweight WebP,
 * adaptively compressing resolution and quality to stay strictly within the 70 KB budget.
 */
export async function renderCertificateToWebp(
  cert: Certificate,
  maxBytes: number = MAX_CERTIFICATE_PREVIEW_BYTES
): Promise<RenderedWebpCertificate> {
  const model = buildCertificateModel(cert);
  const brandImg = await loadBrandMarkImage();

  const canvas = document.createElement('canvas');
  let smallestFallback: RenderedWebpCertificate | null = null;

  for (const tier of CERTIFICATE_PREVIEW_TIERS) {
    canvas.width = tier.width;
    canvas.height = tier.height;
    paintCertificateCanvas(canvas, model, brandImg);

    for (const quality of tier.qualities) {
      let dataUrl = canvas.toDataURL('image/webp', quality);
      let mimeType: 'image/webp' | 'image/png' = 'image/webp';
      if (!dataUrl.startsWith('data:image/webp')) {
        dataUrl = canvas.toDataURL('image/png');
        mimeType = 'image/png';
      }

      const bytes = estimateDataUrlBytes(dataUrl);
      const candidate: RenderedWebpCertificate = {
        dataUrl,
        mimeType,
        bytes,
        sizeKb: formatPreviewSizeKb(bytes),
        width: tier.width,
        height: tier.height,
      };

      if (!smallestFallback || candidate.bytes < smallestFallback.bytes) {
        smallestFallback = candidate;
      }

      if (candidate.bytes <= maxBytes) {
        return candidate;
      }

      // PNG ignores quality parameter; break out to try smaller tier
      if (mimeType === 'image/png') {
        break;
      }
    }
  }

  return smallestFallback!;
}

export async function downloadCertificateWebp(cert: Certificate): Promise<string> {
  const rendered = await renderCertificateToWebp(cert);
  const filename = sanitizeCertificateFilename(
    cert.certId,
    rendered.mimeType === 'image/webp' ? 'webp' : 'webp'
  );
  const link = document.createElement('a');
  link.href = rendered.dataUrl;
  link.download = filename;
  document.body.appendChild(link);
  link.click();
  document.body.removeChild(link);
  return filename;
}

/**
 * Generates a print-ready, vector-sharp A4 Landscape PDF certificate for Admin Panel export.
 * Dynamically imports jsPDF so the public landing page bundle stays lightweight for 1GB VPS hosting.
 */
export async function exportCertificatePdf(cert: Certificate): Promise<{ filename: string }> {
  const [{ jsPDF }, brandImg] = await Promise.all([
    import('jspdf'),
    loadBrandMarkImage(),
  ]);

  const model = buildCertificateModel(cert);
  const doc = new jsPDF({
    orientation: 'landscape',
    unit: 'mm',
    format: 'a4',
    compress: true,
  });

  const W = 297;
  const H = 210;

  // 1. Clean warm-sand paper base
  doc.setFillColor(252, 251, 248);
  doc.rect(0, 0, W, H, 'F');

  // Outer Navy Frame & Inner Tangerine Frame
  doc.setDrawColor(15, 32, 60);
  doc.setLineWidth(1.1);
  doc.rect(8, 8, W - 16, H - 16);

  doc.setDrawColor(232, 99, 32);
  doc.setLineWidth(0.35);
  doc.rect(11.5, 11.5, W - 23, H - 23);

  // Corner squares (Navy with Tangerine pop)
  doc.setFillColor(15, 32, 60);
  const cSize = 4.2;
  doc.rect(8, 8, cSize, cSize, 'F');
  doc.rect(W - 8 - cSize, 8, cSize, cSize, 'F');
  doc.rect(8, H - 8 - cSize, cSize, cSize, 'F');
  doc.rect(W - 8 - cSize, H - 8 - cSize, cSize, cSize, 'F');

  // Top navy accent strip
  doc.setFillColor(15, 32, 60);
  doc.rect(11.5, 11.5, W - 23, 2.2, 'F');

  // 2. Institutional Header
  const headerY = 19.5;
  let textLeftX = 20;

  if (brandImg) {
    const logoPng = imageToPngDataUrl(brandImg);
    if (logoPng) {
      const logoH = 13.5;
      const logoW = (brandImg.naturalWidth / Math.max(1, brandImg.naturalHeight)) * logoH;
      doc.addImage(logoPng, 'PNG', 20, headerY, logoW, logoH);
      textLeftX = 20 + logoW + 4.5;
    }
  }

  doc.setTextColor(15, 32, 60);
  doc.setFont('helvetica', 'bold');
  doc.setFontSize(12.5);
  doc.text(model.institutionName, textLeftX, headerY + 4.5);

  doc.setTextColor(200, 75, 14);
  doc.setFont('courier', 'bold');
  doc.setFontSize(7.8);
  doc.text(model.tukLine.toUpperCase(), textLeftX, headerY + 9);

  doc.setTextColor(66, 82, 107);
  doc.setFont('helvetica', 'normal');
  doc.setFontSize(7.8);
  doc.text(`Induk Sertifikasi: ${model.lspLine}`, textLeftX, headerY + 13);

  // Top-right Cert ID box
  const boxW = 68;
  const boxH = 14;
  const boxX = W - 20 - boxW;
  doc.setFillColor(model.isRevoked ? 254 : 253, model.isRevoked ? 242 : 241, model.isRevoked ? 242 : 232);
  doc.setDrawColor(model.isRevoked ? 252 : 242, model.isRevoked ? 165 : 184, model.isRevoked ? 165 : 146);
  doc.setLineWidth(0.35);
  doc.roundedRect(boxX, headerY, boxW, boxH, 2.2, 2.2, 'FD');

  doc.setTextColor(model.isRevoked ? 185 : 200, model.isRevoked ? 28 : 75, model.isRevoked ? 28 : 14);
  doc.setFont('courier', 'bold');
  doc.setFontSize(6.8);
  doc.text(
    model.isRevoked ? 'STATUS: DICABUT (REVOKED)' : 'NOMOR SERTIFIKAT RESMI',
    boxX + boxW - 3.5,
    headerY + 5,
    { align: 'right' }
  );

  doc.setTextColor(15, 32, 60);
  doc.setFont('courier', 'bold');
  doc.setFontSize(10.5);
  doc.text(model.certId, boxX + boxW - 3.5, headerY + 10.8, { align: 'right' });

  // Header divider
  doc.setDrawColor(226, 217, 200);
  doc.setLineWidth(0.35);
  doc.line(20, 38.5, W - 20, 38.5);

  // 3. Title & Recipient
  doc.setTextColor(200, 75, 14);
  doc.setFont('courier', 'bold');
  doc.setFontSize(8.2);
  doc.text('PENGAKUAN KOMPETENSI PROFESI · SKKNI', W / 2, 47.5, { align: 'center' });

  doc.setTextColor(15, 32, 60);
  doc.setFont('helvetica', 'bold');
  doc.setFontSize(26);
  doc.text(model.documentTitle, W / 2, 59, { align: 'center' });

  doc.setFillColor(232, 99, 32);
  doc.rect(W / 2 - 14, 62.5, 28, 1, 'F');

  doc.setTextColor(66, 82, 107);
  doc.setFont('helvetica', 'normal');
  doc.setFontSize(10);
  const subtitleLines = doc.splitTextToSize(model.documentSubtitle, 195);
  doc.text(subtitleLines, W / 2, 71, { align: 'center' });

  // Recipient Name (classic serif elegance)
  doc.setTextColor(15, 32, 60);
  doc.setFont('times', 'bold');
  doc.setFontSize(model.holder.length > 34 ? 22 : 27);
  doc.text(model.holder, W / 2, 91, { align: 'center' });

  doc.setDrawColor(207, 195, 174);
  doc.setLineWidth(0.35);
  doc.line(W / 2 - 68, 95.5, W / 2 + 68, 95.5);

  // 4. Competency Scheme Box (Warm Sand fill)
  const panelW = 224;
  const panelH = 28.5;
  const panelX = (W - panelW) / 2;
  const panelY = 102;
  doc.setFillColor(246, 242, 234);
  doc.setDrawColor(226, 217, 200);
  doc.setLineWidth(0.35);
  doc.roundedRect(panelX, panelY, panelW, panelH, 3, 3, 'FD');

  doc.setTextColor(100, 112, 130);
  doc.setFont('courier', 'bold');
  doc.setFontSize(7.5);
  doc.text('DINYATAKAN KOMPETEN PADA SKEMA SERTIFIKASI OKUPASI', W / 2, panelY + 6.5, {
    align: 'center',
  });

  doc.setTextColor(15, 32, 60);
  doc.setFont('helvetica', 'bold');
  doc.setFontSize(16.5);
  doc.text(model.scheme, W / 2, panelY + 15.5, { align: 'center' });

  doc.setTextColor(200, 75, 14);
  doc.setFont('courier', 'bold');
  doc.setFontSize(8.2);
  doc.text(
    `Grup Unit: ${model.unitGroup}   |   Berlaku: ${model.validityRange}   |   Reg. Asesor: ${model.regBnsp}`,
    W / 2,
    panelY + 23.2,
    { align: 'center' }
  );

  // 5. Dual Signature Block & Center Official Seal
  const sigTopY = 141;
  const leftSigX = 72;
  const rightSigX = W - 72;

  doc.setTextColor(66, 82, 107);
  doc.setFont('helvetica', 'normal');
  doc.setFontSize(8.8);
  doc.text(model.cityAndDate, rightSigX, sigTopY, { align: 'center' });

  doc.setFont('helvetica', 'bold');
  doc.setFontSize(8.2);
  doc.text('Penanggung Jawab TUK-2121-067', leftSigX, sigTopY + 5.5, { align: 'center' });
  doc.text('Asesor Kompetensi Penguji', rightSigX, sigTopY + 5.5, { align: 'center' });

  // Signature lines
  doc.setDrawColor(168, 159, 145);
  doc.setLineWidth(0.3);
  doc.line(leftSigX - 33, sigTopY + 22, leftSigX + 33, sigTopY + 22);
  doc.line(rightSigX - 33, sigTopY + 22, rightSigX + 33, sigTopY + 22);

  doc.setTextColor(15, 32, 60);
  doc.setFont('helvetica', 'bold');
  doc.setFontSize(9.5);
  doc.text(model.directorName, leftSigX, sigTopY + 27.5, { align: 'center' });
  doc.text(model.assessor, rightSigX, sigTopY + 27.5, { align: 'center' });

  doc.setTextColor(100, 112, 130);
  doc.setFont('helvetica', 'normal');
  doc.setFontSize(7.8);
  doc.text('Direktur Utama · PT Dharma Masagi Indonesia', leftSigX, sigTopY + 32, {
    align: 'center',
  });
  doc.text(`No. Reg. BNSP: ${model.regBnsp}`, rightSigX, sigTopY + 32, {
    align: 'center',
  });

  // Center Seal (Tangerine + Navy)
  const sealX = W / 2;
  const sealY = sigTopY + 17;
  doc.setDrawColor(model.isRevoked ? 220 : 232, model.isRevoked ? 38 : 99, model.isRevoked ? 38 : 32);
  doc.setLineWidth(0.6);
  doc.circle(sealX, sealY, 12.5, 'S');
  doc.setLineWidth(0.25);
  doc.circle(sealX, sealY, 10.6, 'S');

  doc.setFont('courier', 'bold');
  doc.setFontSize(6.5);
  doc.setTextColor(model.isRevoked ? 185 : 15, model.isRevoked ? 28 : 32, model.isRevoked ? 28 : 60);
  doc.text('TUK-2121-067', sealX, sealY - 3.2, { align: 'center' });
  doc.setTextColor(model.isRevoked ? 220 : 200, model.isRevoked ? 38 : 75, model.isRevoked ? 38 : 14);
  doc.setFontSize(7);
  doc.text(model.isRevoked ? 'DICABUT' : 'TERVERIFIKASI', sealX, sealY + 1, { align: 'center' });
  doc.setTextColor(100, 112, 130);
  doc.setFontSize(5.8);
  doc.text('BNSP · SKKNI', sealX, sealY + 5, { align: 'center' });

  // 6. Bottom SHA-256 Strip (Deep Navy + Tangerine heading + Sand digest)
  const stripY = H - 27;
  doc.setFillColor(15, 32, 60);
  doc.roundedRect(20, stripY, W - 40, 11, 2, 2, 'F');

  doc.setTextColor(251, 146, 86);
  doc.setFont('courier', 'bold');
  doc.setFontSize(6.6);
  doc.text('CAP INTEGRITAS SHA-256', 24, stripY + 4);

  doc.setTextColor(246, 241, 231);
  doc.setFont('courier', 'normal');
  doc.setFontSize(7.4);
  doc.text(model.groupedDigest, 24, stripY + 8.4);

  doc.setTextColor(191, 183, 168);
  doc.setFont('courier', 'bold');
  doc.setFontSize(6.4);
  doc.text('DOKUMEN RESMI · TUK-2121-067', W - 24, stripY + 6.5, { align: 'right' });

  // 7. Revoked Stamp Overlay if applicable
  if (model.isRevoked) {
    doc.setTextColor(220, 38, 38);
    doc.setFont('helvetica', 'bold');
    doc.setFontSize(34);
    doc.text('DICABUT / REVOKED', W / 2, H / 2 + 6, {
      align: 'center',
      angle: 16,
    });
  }

  // PDF document properties
  doc.setProperties({
    title: `Sertifikat Kompetensi ${model.certId} - ${model.holder}`,
    subject: `${model.scheme} (${model.unitGroup})`,
    author: 'PT Dharma Masagi Indonesia (TUK-2121-067)',
    creator: 'Portal TUK-2121-067',
  });

  const filename = sanitizeCertificateFilename(cert.certId, 'pdf');
  doc.save(filename);
  return { filename };
}
