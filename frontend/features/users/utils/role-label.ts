const roleLabels: Record<string, string> = {
  super_admin: "Administrator",
  general_manager: "General Manager",
  hr: "HR",
  staff_hr: "Staf HR",
  staff_hr_ga: "Staf HR / GA",
  employee: "Karyawan",
};

export function roleLabel(name: string): string {
  return roleLabels[name] ?? name.replaceAll("_", " ").replace(/^\p{L}/u, character => character.toUpperCase());
}
