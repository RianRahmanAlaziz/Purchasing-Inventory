"use client";

import { useId, useState, type InputHTMLAttributes } from "react";
import { decimalInputText, parseDecimalInput, type DecimalRules } from "@/lib/decimal-input";

type Props = Omit<InputHTMLAttributes<HTMLInputElement>, "value" | "onChange" | "type" | "min" | "max"> & DecimalRules & {
  value: string; onChange: (value: string) => void;
};

export function DecimalInput({ value, onChange, places = 3, min, max, whole, ...props }: Props) {
  const [input, setInput] = useState(() => ({ value, text: decimalInputText(value) }));
  const id = useId();
  if (value !== input.value) setInput({ value, text: decimalInputText(value) });
  const shown = value === input.value ? input.text : decimalInputText(value);
  const result = parseDecimalInput(shown, { places, min, max, whole });
  return <>
    <input maxLength={32} {...props} type="text" inputMode="decimal" value={shown} aria-invalid={!!result.error || props["aria-invalid"] || undefined}
      aria-describedby={[props["aria-describedby"], result.error ? id : ""].filter(Boolean).join(" ") || undefined}
      ref={element => { element?.setCustomValidity(result.error); }}
      onChange={event => {
        const text = event.target.value;
        const next = parseDecimalInput(text, { places, min, max, whole });
        event.target.setCustomValidity(next.error);
        setInput({ value: next.value, text });
        onChange(next.value);
      }} onBlur={event => {
        if (!result.error) setInput({ value, text: decimalInputText(value) });
        props.onBlur?.(event);
      }}/>
    {result.error && <small id={id} className="form-error">{result.error}</small>}
  </>;
}
