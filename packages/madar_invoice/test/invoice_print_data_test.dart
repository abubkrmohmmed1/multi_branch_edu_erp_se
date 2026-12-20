import 'dart:convert';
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

  test('leaves old invoices and drafts without an issuer, with no fallbacks',
      () {
    final legacy = InvoicePrintData.fromInvoice({
      'invoice_number': 'LEGACY',
      'state': 'posted',
      'issued_by_name': '  ',
      'created_by_name': 'Draft creator',
      'approved_by_name': 'Separate approver',
      'collected_by_name': 'Payment collector',
    });
    expect(legacy.issuer, isNull);
    expect(
        InvoicePrintData.fromInvoice({'issued_by_name': 123}).issuer, isNull);
    expect(
        InvoicePrintData.fromInvoice({
          'state': 'draft',
          'issued_by_name': 'A name on a draft is not a posted issuer',
        }).issuer,
        isNull);
    expect(
        InvoicePrintData.fromInvoice({
          'state': 'cancel',
          'issued_by_name': '  سارة أحمد إبراهيم  ',
        }).issuer,
        'سارة أحمد إبراهيم');
  });

  test('renders issuer in both languages, old invoices, and unsigned drafts',
      () async {
    final regular = ByteData.sublistView(
        File('assets/NotoSansArabic-Regular.ttf').readAsBytesSync());
    final bold = ByteData.sublistView(
        File('assets/NotoSansArabic-Bold.ttf').readAsBytesSync());
    final cases = {
      'posted': ('posted', 'ندى أحمد عبد الله'),
      'legacy': ('posted', null),
      'draft': ('draft', 'A name on a draft is not a posted issuer'),
      'long-name': (
        'posted',
        'مريم نور الدين عبد الرحمن أحمد عبد اللطيف عبد القادر عبد الله الأمين محمد عثمان عبد الوهاب',
      ),
    };
    final samples = Platform.environment['INVOICE_ISSUER_SAMPLE_DIR'];
    for (final entry in cases.entries) {
      final (state, name) = entry.value;
      final invoice = InvoicePrintData.fromInvoice({
        'invoice_number': 'INV-SYNTHETIC-${entry.key}',
        'state': state,
        'status': 'unpaid',
        'created_at': '2026-12-18',
        'currency_code': 'SDG',
        'gross_amount': '60000.00',
        'net_amount': '60000.00',
        'paid_amount': '0.00',
        if (name != null) 'issued_by_name': name,
        if (entry.key != 'legacy')
          'print_lines': [
            {'kind': 'tuition', 'amount': '60000.00'}
          ],
        'print_contact': {
          'address': 'شارع المدرسة',
          'phones': ['+249 000 000 000'],
          'social_links': ['https://example.invalid/school'],
        },
      }, institution: 'مدرسة تجريبية', student: 'محمد علي');
      expect(invoice.issuer, state == 'draft' ? null : name);
      for (final arabic in [true, false]) {
        final pdf = await buildInvoicePdf(invoice,
            arabic: arabic, regularFont: regular, boldFont: bold);
        expect(RegExp(r'/Type\s*/Page\b').allMatches(latin1.decode(pdf)),
            hasLength(1));
        if (samples != null) {
          final language = arabic ? 'ar' : 'en';
          File('$samples/${entry.key}-$language.pdf').writeAsBytesSync(pdf);
        }
      }
    }
  });

  test('uses only a complete recorded fee snapshot and keeps exact cents', () {
    final invoice = InvoicePrintData.fromInvoice({
      'print_lines': [
        {'kind': 'tuition', 'amount': '200.00'},
        {'kind': 'transport', 'amount': '25.40'},
        {'kind': 'vat', 'amount': '21.54'},
      ],
    });
    expect(invoice.lines.map((item) => item.kind),
        ['tuition', 'transport', 'vat']);
    expect(invoice.lines.map((item) => item.amount), [20000, 2540, 2154]);
    expect(InvoicePrintData.fromInvoice({}).lines, isEmpty);
    expect(
        InvoicePrintData.fromInvoice({
          'print_lines': [
            {'kind': 'tuition', 'amount': '200.00'},
            {'kind': 'payment', 'amount': '1.00'},
          ]
        }).lines,
        isEmpty);
  });

  test(
      'keeps long Arabic and English invoices on one A4 page with link targets',
      () async {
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
        'social_links': [
          for (var i = 0; i < 4; i++)
            'https://example.invalid/${List.filled(125, i).join()}',
          'http://example.invalid/unsafe',
        ],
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
      final pdfSource = latin1.decode(pdf);
      expect(RegExp(r'/Type\s*/Page\b').allMatches(pdfSource), hasLength(1));
      for (final link in data.socialLinks.take(4)) {
        expect(pdfSource, contains('/URI($link)'));
      }
      expect(pdfSource, isNot(contains('http://example.invalid/unsafe')));
    }
  });

  test('renders dated additions and signed credits with exact annual amounts',
      () async {
    final data = InvoicePrintData.fromInvoice({
      'invoice_number': 'INV-QA-ANNUAL',
      'currency_code': 'SDG',
      'academic_year': '2026-2027',
      'state': 'posted',
      'status': 'partial',
      'print_issued_on': '2026-12-19',
      'created_at': '2026-12-18',
      'due_date': '2027-01-19',
      'print_base_gross': '100.00',
      'gross_amount': '125.40',
      'net_amount': '120.30',
      'paid_amount': '100.00',
      'print_lines': [
        {'kind': 'tuition', 'amount': '100.00'}
      ],
      'print_adjustments': [
        {
          'kind': 'initial',
          'label': 'زي مدرسي',
          'amount': '12.00',
          'date': '2026-12-19'
        },
        {
          'kind': 'addition',
          'label': 'كتب دراسية',
          'amount': '13.40',
          'date': '2026-12-20'
        },
        {
          'kind': 'credit',
          'label': 'CN-QA-001',
          'amount': '-5.10',
          'date': '2026-12-21'
        },
        {
          'kind': 'credit',
          'label': 'invalid positive credit',
          'amount': '2.00'
        },
        {'kind': 'payment', 'label': 'not a charge', 'amount': '99.00'},
      ],
    }, institution: 'مدرسة النموذج', student: 'طالب تجريبي');
    expect(data.issued, '2026-12-19');
    expect(data.remaining, 2030);
    expect(data.baseGross, 10000);
    expect(data.adjustments.map((line) => line.amount), [1200, 1340, -510]);
    final regular = ByteData.sublistView(
        File('assets/NotoSansArabic-Regular.ttf').readAsBytesSync());
    final bold = ByteData.sublistView(
        File('assets/NotoSansArabic-Bold.ttf').readAsBytesSync());
    final pdf = await buildInvoicePdf(data,
        arabic: true, regularFont: regular, boldFont: bold);
    expect(RegExp(r'/Type\s*/Page\b').allMatches(latin1.decode(pdf)),
        hasLength(1));
    final sample = Platform.environment['ANNUAL_INVOICE_PDF_SAMPLE'];
    if (sample != null) File(sample).writeAsBytesSync(pdf);
  });
}
