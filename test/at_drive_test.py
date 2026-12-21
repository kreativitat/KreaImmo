# Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
# SPDX-License-Identifier: GPL-3.0-or-later
"""Synthetic AT layout checks. Run with python3 -B -m unittest discover -s test -p at_drive_test.py."""
import unittest

from scripts.at_drive import extract


SAMPLE = """RECIBO DE RENDA ELETRÓNICO    Original
RECIBO DE RENDA N.º 888/12 DATA DE EMISSÃO 2026-02-01
EMITENTE
Example 111111111
LOCADOR/SUBLOCADOR (SENHORIO)/CEDENTE
Example 111111111
LOCATARIO/SUBLOCATÁRIO (INQUILINO)/CESSIONÁRIO
Tenant 222222222
TIPO DE CONTRATO IDENTIFICAÇÃO DO IMÓVEL
111111 Urbano 123 A
Período a que respeita a renda 2026-01-01 a 2026-01-31 Valor 1.250,00 €
Retenção de IRS (Example) 250,00 €
IMPORTÂNCIA RECEBIDA A TÍTULO DE: Renda Caução Adiantamento Importância Recebida 1.000,00 €
Data de recebimento: 2026-01-28
https://www.portaldasfinancas.gov.pt
"""


class DriveReceipts(unittest.TestCase):
    def test_variants(self):
        older = SAMPLE.replace("N.º", "N.").replace("Urbano", "Urban").replace("recebimento:", "")
        for text in (SAMPLE, older):
            row = extract(text, [223])
            self.assertEqual((row["contract"], row["number"], row["article"]), ("888", "12", "111111-U-123-A"))
            self.assertEqual((row["gross"], row["withheld"], row["net"]), (125000, 25000, 100000))
        self.assertIsNone(extract("Documento de cobrança", []))

    def test_review(self):
        for marks in ([], [267], [223, 335]):
            with self.assertRaises(ValueError):
                extract(SAMPLE, marks)
        for text in (SAMPLE + "ANULADO", SAMPLE.replace("250,00 €\nIMPORT", "240,00 €\nIMPORT"),
                     SAMPLE.replace("222222222", "222222222 333333333"), SAMPLE + SAMPLE):
            with self.assertRaises(ValueError):
                extract(text, [223])
