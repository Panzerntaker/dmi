export type ProgramScheme = 'bnsp' | 'mandiri';
export type ProgramCategory = 'data' | 'rpl' | 'bisnis';
export type RegistrationStatus = 'pending' | 'confirmed' | 'paid' | 'cancelled';
export type CertificateStatus = 'active' | 'revoked';
export type InquiryStatus = 'new' | 'in_progress' | 'resolved';
export type AffiliationType = 'Pelajar/Mahasiswa' | 'Umum' | 'Perusahaan';

export interface ProgramUnit {
  code: string;
  title: string;
  type: string;
}

export interface CurriculumDay {
  day: string;
  items: string[];
}

export interface ProgramBatch {
  label: string;
  mode: string;
  place: string;
  seats: number;
}

export interface Program {
  id: string;
  regCode: string;
  title: string;
  scheme: ProgramScheme;
  schemeLabel: string;
  schemeCode: string;
  cat: ProgramCategory;
  catLabel: string;
  price: number;
  feeUji: number;
  feeLatih: number;
  jp: number;
  unitGroup: string;
  audience: string;
  outcome: string;
  delivery: string;
  req: string[];
  units: ProgramUnit[];
  curriculum: CurriculumDay[];
  batches: ProgramBatch[];
  active: boolean;
  createdAt?: string;
  updatedAt?: string;
}

export interface Registration {
  regCode: string;
  userId: string;
  programId: string;
  programTitle: string;
  scheme: ProgramScheme;
  batchLabel: string;
  batchPlace: string;
  name: string;
  email: string;
  phone: string;
  affiliation: AffiliationType;
  totalPrice: number;
  status: RegistrationStatus;
  adminNote: string;
  createdAt: string;
  updatedAt: string;
}

export interface Certificate {
  certId: string;
  holder: string;
  scheme: string;
  unitGroup: string;
  issued: string;
  issuedLabel: string;
  validLabel: string;
  assessor: string;
  regBnsp: string;
  tuk: string;
  lsp: string;
  status: CertificateStatus;
  /** Cap integritas v2 dari server (HMAC). Klien tidak menghitungnya. */
  digest?: string;
  issuedByUid: string;
  createdAt?: string;
  updatedAt?: string;
}

export interface Inquiry {
  id: string;
  name: string;
  email: string;
  topic: string;
  message: string;
  status: InquiryStatus;
  createdAt: string;
  updatedAt: string;
}

export interface AdminRecord {
  uid: string;
  email: string;
  label: string;
  addedBy: string;
  createdAt: string;
}

export interface PartnerInstitution {
  id: string;
  no: string;
  name: string;
  shortCode: string;
  logoUrl: string;
  kind: string;
}

export interface AuthUser {
  uid: string;
  email: string;
  displayName: string;
  role: 'member' | 'admin';
  emailVerified: boolean;
}

export interface AssessorPerson {
  id: string;
  name: string;
  initials: string;
  role: string;
  photoUrl: string;
  focalPosition: string;
  tags: string[];
  email: string;
  instagramHandle: string;
  instagramUrl: string;
}
