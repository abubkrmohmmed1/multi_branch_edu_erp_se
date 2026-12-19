import 'dart:io';
import 'dart:typed_data';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_invoice/invoice_print_data.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  test('keeps currency and cents and does not invent missing paid amount', () {
    final invoice = InvoicePrintData.fromInvoice({
      'invoice_number': 'INV/2026-05',
      'currency_code': 'SDG',
      'net_amount': '42000.25',
      'paid_amount': '12500.10',
      'created_at': '2026-12-12T15:12:00.000000Z',
    });
    expect(invoice.filename, 'invoice-INV_2026-05.pdf');
    expect(invoice.remaining, 2950015);
    expect(invoice.currency, 'SDG');
    expect(invoice.issued, '2026-12-12');
    expect(InvoicePrintData.fromInvoice({'net_amount': '100.10'}).remaining,
        isNull);
  });

  test('takes print metadata from the invoice, never the current viewer', () {
    final data = InvoicePrintData.fromInvoice({
      'invoice_number': 'INV-REVIEW-044',
      'branch_name': 'فرع الفاتورة',
      'issued_by_name': 'المحاسب الذي أصدر الفاتورة',
      'print_contact': {
        'address': 'عنوان الفرع',
        'phones': [' +249 000 001 ', '', 1],
        'social_links': ['https://example.invalid/school'],
      },
    }, branch: 'Viewer branch');
    expect(data.branch, 'فرع الفاتورة');
    expect(data.address, 'عنوان الفرع');
    expect(data.phones, ['+249 000 001']);
    expect(data.socialLinks, ['https://example.invalid/school']);
    expect(data.issuer, 'المحاسب الذي أصدر الفاتورة');
    expect(InvoicePrintData.fromInvoice({'invoice_number': 'LEGACY'}).issuer,
        isNull);
  });

  test('builds an Arabic and English PDF with bundled fonts', () async {
    final data = InvoicePrintData.fromInvoice({
      'invoice_number': 'INV-REVIEW-001',
      'currency_code': 'SDG',
      'net_amount': '42000.25',
      'paid_amount': '12500.10',
      'status': 'partial',
      'issued_by_name': 'اسم تجريبي',
      'print_contact': {
        'address': List.filled(5, 'شارع المثال، مبنى ١٠٥').join(' '),
        'phones': List.generate(4, (i) => '+249 000 00$i'),
        'social_links': List.generate(
            4, (i) => 'https://example.invalid/${List.filled(125, i).join()}'),
      },
    }, institution: 'مدرسة تجريبية', student: 'مريم أحمد محمد عبدالله');
    final regular = ByteData.sublistView(
        File('assets/NotoSansArabic-Regular.ttf').readAsBytesSync());
    final bold = ByteData.sublistView(
        File('assets/NotoSansArabic-Bold.ttf').readAsBytesSync());
    for (final arabic in [true, false]) {
      final pdf = await buildInvoicePdf(data,
          arabic: arabic, regularFont: regular, boldFont: bold);
      expect(String.fromCharCodes(pdf.take(5)), '%PDF-');
      expect(pdf.length, greaterThan(1000));
    }
  });
}
