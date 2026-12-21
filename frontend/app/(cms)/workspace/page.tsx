import { connection } from "next/server";
import { Launcher } from "@/features/workspace/Launcher";

export default async function WorkspacePage() {
  await connection();
  const date = new Intl.DateTimeFormat("id-ID", { dateStyle: "full", timeZone: "Asia/Jakarta" }).format(new Date());
  return <Launcher date={date}/>;
}
