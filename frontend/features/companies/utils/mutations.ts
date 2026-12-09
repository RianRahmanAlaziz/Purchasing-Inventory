import type { Company } from "../types/index.ts";

export function normalizeCompany(company: Company): Company {
  return { ...company, id: String(company.id), ...(company.po_prefix === undefined ? {} : {
    po_prefix: company.po_prefix?.trim().toUpperCase() || null,
  }) };
}

export function companyPayload(company: Company) {
  const { name, address, phone, email, logo, po_prefix } = normalizeCompany(company);
  return { name, address, phone, email, logo, ...(po_prefix === undefined ? {} : { po_prefix }) };
}

export function removeCompany(companies: Company[], activeId: string, id: string) {
  if (!companies.some(company => company.id === id)) throw new Error("PT tidak ditemukan.");
  const remaining = companies.filter(company => company.id !== id);
  return { companies: remaining, activeId: activeId === id ? remaining[0]?.id || "" : activeId };
}
