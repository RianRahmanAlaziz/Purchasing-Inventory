"use client";

import { useState, type FormEvent } from "react";
import { Brand } from "@/components/layouts/Brand";
import { brand } from "@/lib/brand";
import { Icon } from "@/components/ui/Icon";
import {
  purchaseOrderHref,
  type PurchaseOrderDestination,
} from "@/features/dashboard/constants/navigation";
import { api, type ApiUser } from "@/lib/api";
import "./login.css";

export function LoginView({
  destination,
}: {
  destination?: PurchaseOrderDestination;
}) {
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [visible, setVisible] = useState(false);
  const [error, setError] = useState("");
  const [submitting, setSubmitting] = useState(false);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();

    if (submitting) return;

    setError("");
    setSubmitting(true);

    try {
      const {
        data: { user },
      } = await api<{ user: ApiUser }>("auth/login", {
        method: "POST",
        body: {
          email: email.trim(),
          password,
        },
      });

      window.location.replace(
        (destination && purchaseOrderHref(user, destination)) ??
        "/workspace"
      );
    } catch (cause) {
      setError(
        cause instanceof Error
          ? cause.message
          : "Gagal masuk. Coba lagi."
      );

      setSubmitting(false);
    }
  }

  return (
    <main className="ris-login-page ris-login-redesign">
      <div className="ris-login-shell">

        {/* Branding dan ilustrasi Workspace */}
        <section
          className="ris-login-story"
          aria-label={brand.name}
        >
          <Brand />

          <div className="ris-login-storyContent">
            <div
              className="ris-login-illustration"
              aria-hidden="true"
            >
              <svg
                viewBox="0 0 224 176"
                width="224"
                height="176"
                fill="none"
                focusable="false"
              >
                <ellipse
                  cx="112"
                  cy="88"
                  rx="99"
                  ry="68"
                  transform="rotate(-23 112 88)"
                  stroke="currentColor"
                  strokeOpacity=".23"
                />

                <ellipse
                  cx="112"
                  cy="88"
                  rx="99"
                  ry="68"
                  transform="rotate(23 112 88)"
                  stroke="currentColor"
                  strokeOpacity=".13"
                />

                <path
                  d="M112 34V17H159M59 88H25M165 88H199M112 142V159H65"
                  stroke="currentColor"
                  strokeOpacity=".55"
                  strokeWidth="1.5"
                  strokeDasharray="4 5"
                  strokeLinecap="round"
                />

                <rect
                  x="54"
                  y="30"
                  width="116"
                  height="116"
                  rx="28"
                  fill="white"
                  fillOpacity=".10"
                  stroke="white"
                  strokeOpacity=".40"
                />

                <rect
                  x="62"
                  y="38"
                  width="100"
                  height="100"
                  rx="22"
                  fill="white"
                  fillOpacity=".05"
                  stroke="white"
                  strokeOpacity=".13"
                />

                <rect
                  x="77"
                  y="53"
                  width="31"
                  height="31"
                  rx="8"
                  fill="#e5efff"
                />

                <rect
                  x="116"
                  y="53"
                  width="31"
                  height="31"
                  rx="8"
                  fill="currentColor"
                  fillOpacity=".23"
                  stroke="currentColor"
                  strokeOpacity=".65"
                />

                <rect
                  x="77"
                  y="92"
                  width="31"
                  height="31"
                  rx="8"
                  fill="currentColor"
                  fillOpacity=".23"
                  stroke="currentColor"
                  strokeOpacity=".65"
                />

                <rect
                  x="116"
                  y="92"
                  width="31"
                  height="31"
                  rx="8"
                  fill="currentColor"
                  fillOpacity=".23"
                  stroke="currentColor"
                  strokeOpacity=".65"
                />

                <path
                  d="M85 63h15M85 68h11M85 73h15"
                  stroke="#244897"
                  strokeWidth="2"
                  strokeLinecap="round"
                />

                <path
                  d="M124 68h15M131.5 60.5v15M85 107.5h15M124 107.5h15"
                  stroke="currentColor"
                  strokeWidth="1.8"
                  strokeLinecap="round"
                />

                <circle cx="159" cy="17" r="4" fill="#c8dcff" />
                <circle cx="25" cy="88" r="4" fill="#c8dcff" />
                <circle cx="199" cy="88" r="4" fill="#c8dcff" />
                <circle cx="65" cy="159" r="4" fill="#c8dcff" />
              </svg>
            </div>

            <h1>Satu akun untuk semua aplikasi.</h1>

            <p>
              Akses pekerjaan dan data operasional Anda dari
              satu tempat.
            </p>
          </div>
        </section>

        {/* Form login */}
        <section
          className="ris-login-formSide"
          aria-labelledby="login-title"
        >
          <div className="ris-login-formWrap">
            <h2 id="login-title">Selamat datang</h2>

            <p className="ris-login-intro">
              Masuk untuk mengakses workspace Anda.
            </p>

            <form
              className="ris-login-form"
              onSubmit={submit}
            >
              <label htmlFor="login-email">
                Email
              </label>

              <input
                id="login-email"
                name="email"
                type="email"
                autoComplete="username"
                placeholder="nama@perusahaan.co.id"
                required
                maxLength={255}
                value={email}
                onChange={(event) => {
                  setEmail(event.target.value);
                  setError("");
                }}
                aria-invalid={!!error}
                aria-describedby={
                  error ? "login-error" : undefined
                }
              />

              <label htmlFor="login-password">
                Kata sandi
              </label>

              <div className="ris-login-passwordField">
                <input
                  id="login-password"
                  name="password"
                  type={visible ? "text" : "password"}
                  autoComplete="current-password"
                  placeholder="Masukkan kata sandi"
                  required
                  value={password}
                  onChange={(event) => {
                    setPassword(event.target.value);
                    setError("");
                  }}
                  aria-invalid={!!error}
                  aria-describedby={
                    error ? "login-error" : undefined
                  }
                />

                <button
                  type="button"
                  onClick={() => setVisible(!visible)}
                  aria-label={
                    visible
                      ? "Sembunyikan kata sandi"
                      : "Tampilkan kata sandi"
                  }
                  aria-pressed={visible}
                  title={
                    visible
                      ? "Sembunyikan kata sandi"
                      : "Tampilkan kata sandi"
                  }
                >
                  <Icon name="eye" size={19} />
                </button>
              </div>

              {error && (
                <p
                  id="login-error"
                  className="ris-login-error"
                  role="alert"
                >
                  {error}
                </p>
              )}

              <button
                type="submit"
                className="ris-login-submit"
                disabled={submitting}
              >
                {submitting
                  ? "Membuka workspace..."
                  : "Masuk"}

                <Icon name="arrow" size={18} />
              </button>
            </form>
          </div>
        </section>
      </div>

      <footer>{brand.footer}</footer>
    </main>
  );
}