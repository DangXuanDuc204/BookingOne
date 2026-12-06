# BookingOne — Vietnam Legal & Regulatory Compliance Checklist (2025–2026 Verified Framework)

> **MANDATORY DISCLAIMER:** This document is an **engineering compliance checklist ONLY** and **does NOT constitute legal or tax advice**. Every statutory obligation below **MUST** be reviewed, tailored, and formally signed off by qualified **Vietnamese legal counsel and certified tax advisors** prior to commercial launch.

---

## 1. Summary of Verified 2025–2026 Vietnamese Legal Framework Updates

Legacy 2013–2023 citations (Decree 13/2023/ND-CP, Decree 52/2013/ND-CP, Circular 78/2021/TT-BTC) have been superseded or amended in 2025–2026. Commercial go-live governance for BookingOne MUST align with the following verified current instruments:

| Compliance Domain | Superseded Legacy Citation | Current Governing Framework (2025–2026) | Effective Date |
|---|---|---|---|
| **Personal Data Protection** (*Bảo vệ dữ liệu cá nhân*) | Decree No. 13/2023/ND-CP | **Law on Personal Data Protection 2025** (**Law No. 91/2025/QH15**, passed 2025-06-26) & Guiding **Decree No. 356/2025/ND-CP** (promulgated 2025-12-31, officially replacing Decree 13/2023/ND-CP) | **2026-01-01** |
| **E-Commerce Platform & MOIT Registration** (*Thương mại điện tử*) | Decree No. 52/2013/ND-CP & Decree No. 85/2021/ND-CP | **Law on E-Commerce 2025** (**Law No. 122/2025/QH15**, passed 2025-12-10, superseding Decree 52/2013 & 85/2021 framework) | **2026-07-01** *(transitioning from Decree 52/85 prior to effective date)* |
| **Electronic Invoices** (*Hóa đơn điện tử*) | Decree No. 123/2020/ND-CP & Circular No. 78/2021/TT-BTC | **Decree No. 70/2025/ND-CP** (issued 2025-03-20, amending Decree 123/2020/ND-CP) & **Circular No. 32/2025/TT-BTC** (issued 2025-05-31, replacing Circular 78/2021/TT-BTC) | **2025-06-01** |
| **E-Commerce Platform Tax Withholding** (*Khấu trừ & nộp thuế thay*) | *(New statutory regime)* | **Decree No. 117/2025/ND-CP** (promulgated 2025-06-09) governing tax administration for business activities on e-commerce and digital platforms | **2025-07-01** |

---

## 2. Domain-by-Domain Engineering & Counsel Action Checklist

### 2.1 Personal Data Protection — Law No. 91/2025/QH15 & Decree No. 356/2025/ND-CP
**Impact on BookingOne:** BookingOne collects customer identity, email, phone, booking history, refund bank account details (sensitive financial data), and partner KYC documents (`storage_secure_partner_docs/`), and integrates external services (Google OAuth, SMTP relay, map/CDN resources).

- [ ] **Explicit Opt-In Consent:** Ensure registration (`dang-ky.php`), booking checkout (`dat-phong.php`), and partner onboarding (`hop-tac.php`) record timestamped, unambiguous affirmative consent (silence/pre-ticked boxes are invalid under Law 91/2025/QH15).
- [ ] **Data Subject Rights Operationalization:** Publish and operationalize workflows for data subjects to request **access, rectification, consent withdrawal, restriction, and deletion/anonymization** (while preserving statutory tax/accounting retention via pseudonymization/de-identification rather than breaking `DATPHONG`/`THANHTOAN` FK integrity).
- [ ] **Impact Assessment Filings (60-Day Statutory Window):**
  - Prepare & file **Personal Data Processing Impact Assessment (DPIA)** dossier with the competent authority (Department of Cybersecurity and High-Tech Crime Prevention — A05 / MPS) within 60 days of commencing processing.
  - Prepare & file **Outbound Transfer Impact Assessment (OTIA)** dossier within 60 days for any cross-border transfer of personal data (e.g., Google OAuth APIs, overseas SMTP/cloud backup regions, external analytics/CDNs) — or localize cloud/SMTP hosting inside Vietnam where practicable.
- [ ] **Technical Safeguards Already Implemented (Verify & Maintain):**
  - Outside-webroot ACL-locked storage for secrets, refund proofs (`storage_private/`), and partner KYC docs (`storage_secure_partner_docs/`).
  - AES-256-GCM encrypted daily backups (`database/backup_crypto.php`) + PII masking across `EMAIL_LOG`, `SECURITY_AUDIT_LOG`, refund bank fields, and HTTP access logs.
- [ ] **Breach Notification SOP:** Maintain a documented incident-response escalation tree to notify the competent authority within the statutory window upon any personal data breach.

### 2.2 E-Commerce Platform Governance — Law No. 122/2025/QH15 (Transitioning from Decree 52/2013 & 85/2021)
**Impact on BookingOne:** BookingOne operates as an intermediary online hotel booking marketplace connecting travelers with third-party accommodation partners.

- [ ] **MOIT Registration / Notification:** Complete official e-commerce trading floor registration with the Ministry of Industry and Trade (MOIT — `online.gov.vn`) before public commercial operation.
- [ ] **Published Platform Disclosures:** Maintain current legal entity registration details, tax code, Operating Regulations (*Quy chế hoạt động sàn TMĐT*), Privacy Policy (`chinh-sach-bao-mat.php`), Terms of Use (`dieu-khoan-su-dung.php`), Cancellation/Refund Policy (`chinh-sach-huy.php`), and complaint/dispute resolution mechanism (`ho-tro.php` / `ho-tro-don-dat-phong.php`).
- [ ] **Partner Identity & Business License Verification (KYC):** Enforce mandatory verification of partner legal identity, Enterprise Registration Certificate / Business Household Certificate, tax ID, and signed `HOP_DONG_DOI_TAC` before approving hotels to `da_duyet` / public bookable status.
- [ ] **Transaction Data Retention & Cybersecurity:** Preserve verifiable booking, payment, cancellation, refund, and commission settlement audit logs in compliance with statutory e-commerce retention requirements.

### 2.3 Electronic Invoices — Decree No. 70/2025/ND-CP & Circular No. 32/2025/TT-BTC
**Impact on BookingOne:** Applies to OTA commission/platform service fee invoices issued to partners and any direct accommodation e-invoicing workflows.

- [ ] **E-Invoice Provider Integration:** Integrate a General Department of Taxation (GDT) authorized e-invoice provider (e.g., VNPT, Viettel S-Invoice, MISA meInvoice, BKAV) for automated commission fee invoices upon monthly settlement (`HOA_HONG_QUYET_TOAN`).
- [ ] **Issuance Timing & Error Handling:** Align invoice issuance timestamps (`Asia/Ho_Chi_Minh`) and post-issuance error corrections strictly with Decree 70/2025/ND-CP rules (issuing **adjustment or replacement e-invoices** rather than legacy invoice cancellation where required by law).
- [ ] **Clear Allocation of Accommodation Invoicing:** Clearly disclose in BookingOne Terms and Checkout UI whether the **partner hotel** or the **platform** issues the VAT e-invoice for the room stay versus OTA service fees.

### 2.4 E-Commerce Platform Tax Withholding — Decree No. 117/2025/ND-CP
**Impact on BookingOne:** Because BookingOne integrates online payment functionality (VNPAY), Decree 117/2025/ND-CP imposes tax withholding, monthly declaration, and remittance obligations when facilitating payments for **individual and household business accommodation providers** (*cá nhân, hộ kinh doanh*).

- [ ] **Partner Tax Classification in Onboarding KYC:** Classify every onboarded hotel partner into:
  1. **Corporate Enterprise (*Doanh nghiệp*):** Supplies valid Enterprise Tax Code (*Mã số thuế doanh nghiệp*) -> self-declares corporate VAT/CIT (exempt from individual/household platform withholding upon verification).
  2. **Individual / Household Business (*Hộ kinh doanh / Cá nhân kinh doanh*):** Subject to platform tax withholding at transaction settlement under Decree 117/2025/ND-CP (standard service rate reference: **5% VAT** + **2% PIT for resident individuals** / **5% PIT for non-resident individuals** — exact applicable rates & thresholds MUST be confirmed by Vietnamese tax counsel!).
- [ ] **Settlement Ledger Accounting:** Update commission & payout settlement reconciliation (`CAU_HINH_HOA_HONG` / `HOA_HONG_QUYET_TOAN`) before commercial launch to track gross room payment, platform commission, withheld tax amount, net partner payout, and monthly GDT tax remittance vouchers for non-corporate partners.

---

## 3. Pre-Launch Counsel Sign-Off Gate

| Review Area | Owner / Advisor | Target Evidence | Status |
|---|---|---|---|
| Law 91/2025/QH15 + Decree 356/2025/ND-CP (PDPL, DPIA, OTIA, Consent) | Vietnamese Legal Counsel | Signed PDPL memo + filed DPIA/OTIA receipts | [ ] Pending Counsel Sign-Off |
| Law 122/2025/QH15 (MOIT E-Commerce Registration & Operating Regs) | Vietnamese Legal Counsel | MOIT confirmation badge + approved T&Cs | [ ] Pending Counsel Sign-Off |
| Decree 70/2025/ND-CP + Circular 32/2025/TT-BTC (E-Invoicing) | Certified Tax Advisor / Accountant | Authorized e-invoice integration UAT | [ ] Pending Tax Sign-Off |
| Decree 117/2025/ND-CP (Platform Tax Withholding for Individual/Household Sellers) | Certified Tax Advisor / Accountant | Partner KYC tax-status rules + withholding ledger spec | [ ] Pending Tax Sign-Off |
