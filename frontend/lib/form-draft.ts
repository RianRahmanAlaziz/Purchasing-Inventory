export type StoredFormDraft<T> = { signature: string; savedAt: number; submissionKey: string; input: T };

export function readFormDraft<T>(key: string, signature: string): StoredFormDraft<T> | undefined {
  try {
    const raw = sessionStorage.getItem(key);
    if (!raw) return;
    const draft = JSON.parse(raw) as StoredFormDraft<T>;
    if (draft.signature !== signature || !Number.isFinite(draft.savedAt) || Date.now() - draft.savedAt > 86_400_000
      || !/^[0-9a-f-]{36}$/i.test(draft.submissionKey) || !draft.input || typeof draft.input !== "object") return;
    return draft;
  } catch { /* A disabled browser storage must not prevent form entry. */ }
}

export function keepFormDraft<T>(key: string, signature: string, submissionKey: string, input: T) {
  try { sessionStorage.setItem(key, JSON.stringify({ signature, savedAt: Date.now(), submissionKey, input })); }
  catch { /* A disabled browser storage must not prevent form entry. */ }
}

export function clearFormDraft(key: string) {
  try { sessionStorage.removeItem(key); } catch { /* The server copy remains authoritative. */ }
}
