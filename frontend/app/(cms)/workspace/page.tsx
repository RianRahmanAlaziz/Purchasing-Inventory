import { Suspense } from "react";
import { connection } from "next/server";
import { Launcher } from "@/features/workspace/Launcher";

async function WorkspaceDate() {
  await connection();

  const date = new Intl.DateTimeFormat("id-ID", {
    dateStyle: "full",
    timeZone: "Asia/Jakarta",
  }).format(new Date());

  return <>{date}</>;
}

export default function WorkspacePage() {
  return (
    <Launcher
      date={
        <Suspense fallback="Memuat tanggal…">
          <WorkspaceDate />
        </Suspense>
      }
    />
  );
}