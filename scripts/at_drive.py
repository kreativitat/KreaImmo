#!/usr/bin/env python3
"""Read Google Drive for desktop on macOS. Pipe the manifest directly to the trusted CLI."""
# Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
# SPDX-License-Identifier: GPL-3.0-or-later
import argparse
import hashlib
import json
from pathlib import Path
import re
import subprocess
import sys

import fitz  # PyMuPDF


def drive_id(path):
    value = subprocess.check_output(
        ["xattr", "-p", "com.google.drivefs.item-id#S", str(path)],
        timeout=10, stderr=subprocess.DEVNULL, text=True,
    ).strip()
    if not re.fullmatch(r"[a-zA-Z0-9_-]{10,128}", value):
        raise ValueError("Invalid Drive ID")
    return value


def extract(text, marks):
    """Recognize the original page only, including older truncated AT labels."""
    lines = "\n".join(" ".join(line.split()) for line in text.splitlines() if line.strip())
    if not re.search(r"RECIBO DE RENDA\b", lines, re.I):
        return None

    def one(pattern):
        found = re.findall(pattern, lines, re.M)
        if len(found) != 1:
            raise ValueError("Missing or ambiguous field")
        return found[0]

    one(r"^RECIBO DE RENDA(?: ELETRÓNICO)? Original$")
    one(r"https://www\.portaldasfinancas\.gov\.pt\b")
    if re.search(r"anulad|cancelad|sem efeito|substitu", lines, re.I):
        raise ValueError("Review cancellation")
    # In the supported layouts Renda, Caução and Adiantamento are image checkboxes.
    if len(marks) != 1 or marks[0] != 223:
        raise ValueError("Unrecognized payment type")
    date = r"(\d{4}-\d{2}-\d{2})"
    money = r"((?:\d{1,3}(?:\.\d{3})+|\d+),\d{2}) €$"
    contract, number, issued = one(r"^RECIBO DE RENDA N\.º? ([0-9]+)/([0-9]+) DATA DE(?: EMISSÃO)? " + date + "$")
    start, end, gross = one(r"^Período a que respeita a(?: renda)? " + date + " a " + date + " Valor " + money)
    withheld = one(r"^Retenção de IRS .* " + money)
    net = one(r"^IMPORTÂNCIA RECEBIDA A TÍTULO.* Importância Recebida " + money)
    received = one(r"^Data de(?: recebimento:)? " + date + "$")
    district, article, fraction = one(r"^([0-9]{6}) Urbano? ([0-9]+)(?: ([A-Z0-9-]+))?$")
    roles = re.split(r"^EMITENTE$|^LOCADOR/SUBLOCADOR \(SENHORIO\)/CEDENTE$|^LOCATARIO/SUBLOCATÁRIO \(INQUILINO\)/CESSIONÁRIO$|^TIPO DE CONTRATO ", lines, flags=re.M)
    if len(roles) != 5:
        raise ValueError("Ambiguous parties")
    parties = [re.findall(r"\b[0-9]{9}\b", part) for part in roles[1:4]]
    if any(len(ids) != 1 for ids in parties) or parties[0] != parties[1]:
        raise ValueError("Ambiguous taxpayer")
    gross, withheld, net = (int(value.replace(".", "").replace(",", "")) for value in (gross, withheld, net))
    if gross != net + withheld:
        raise ValueError("Inconsistent totals")
    return dict(contract=contract, number=number, issued=issued, start=start, end=end,
                received=received, gross=gross, withheld=withheld, net=net,
                landlord=parties[1][0], tenant=parties[2][0],
                article=f"{district}-U-{article}" + (f"-{fraction}" if fraction else ""))


def read_pdf(path):
    if path.stat().st_size > 5_000_000:
        raise ValueError("Oversized PDF")
    identity = drive_id(path)
    data = path.read_bytes()
    if len(data) > 5_000_000 or not data.startswith(b"%PDF-") or drive_id(path) != identity:
        raise ValueError("Invalid or changed PDF")
    text = subprocess.run(
        ["pdftotext", "-layout", "-f", "1", "-l", "1", "-", "-"],
        input=data, capture_output=True, check=True, timeout=15,
    ).stdout.decode("utf-8")
    with fitz.open(stream=data, filetype="pdf") as pdf:
        marks = [round(img["bbox"][0]) for img in pdf[0].get_image_info()
                 if img["width"] == img["height"] == 128 and 365 <= img["bbox"][1] <= 410]
    fields = extract(text, marks)
    if fields:
        fields.update(file=identity, sha=hashlib.sha256(data).hexdigest())
    return fields


def scan(root):
    folder = drive_id(root)
    rows = []
    skipped = 0
    for year in sorted(root.iterdir()):
        if year.is_symlink() or not year.is_dir() or not re.fullmatch(r"20[0-9]{2}", year.name):
            continue
        for path in sorted(year.iterdir()):
            if path.is_symlink() or not path.is_file() or path.suffix.lower() != ".pdf":
                continue
            row = read_pdf(path)
            if row:
                rows.append(row)
            else:
                skipped += 1
    if not rows or len(rows) > 5000 or folder != drive_id(root):
        raise ValueError("Incomplete source")
    return dict(folder=folder, skipped=skipped, rows=rows)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("folder", type=Path)
    args = parser.parse_args()
    try:
        json.dump(scan(args.folder.resolve(strict=True)), sys.stdout, separators=(",", ":"))
    except (OSError, RuntimeError, ValueError, subprocess.SubprocessError) as exc:
        sys.exit(f"Drive scan stopped ({type(exc).__name__}). Check access and AT document layout.")
