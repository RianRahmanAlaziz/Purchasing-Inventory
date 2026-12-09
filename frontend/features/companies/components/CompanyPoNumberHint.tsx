import Link from "next/link";

export function CompanyPoNumberHint({ prefix, canConfigure, onConfigure }: { prefix?: string | null; canConfigure: boolean; onConfigure?: () => void }) {
  const code = prefix?.trim().toUpperCase();
  return <p className="form-hint">{code
    ? `Contoh nomor PO baru: ${code}-000123. Nomor urut dibuat otomatis.`
    : <>Kode PO PT ini belum diatur. PO baru tetap memakai awalan PO.{" "}
      {canConfigure ? <Link className="text-link" href="/companies" onClick={onConfigure}>Atur Kode PO di Profil Perusahaan.</Link>
        : "Pengelola dapat melengkapinya di Profil Perusahaan."}</>}
  </p>;
}
