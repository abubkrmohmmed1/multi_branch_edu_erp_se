import 'dart:convert';
import 'dart:math' as math;
import 'dart:typed_data';

import 'package:pdf/pdf.dart';
import 'package:pdf/widgets.dart' as pw;

/// A read-only printable view of the invoice fields already visible to a role.
class InvoicePrintData {
  InvoicePrintData.fromInvoice(Map<String, dynamic> invoice,
      {String? institution,
      String? student,
      String? branch,
      this.logoSource,
      String? address,
      List<String>? phones,
      List<String>? socialLinks,
      String? issuer})
      : number = _clean(invoice['invoice_number']) ?? '',
        institution = _clean(institution),
        address = _clean(address ?? _contact(invoice, 'address')),
        phones =
            List.unmodifiable(phones ?? _strings(_contact(invoice, 'phones'))),
        socialLinks = List.unmodifiable(
            socialLinks ?? _strings(_contact(invoice, 'social_links'))),
        issuer = _clean(issuer ?? invoice['issued_by_name']),
        student = _clean(student ?? invoice['student_name']),
        branch = _clean(invoice['branch_name']) ?? _clean(branch),
        year = _clean(invoice['academic_year']),
        issued = _date(invoice['created_at']),
        due = _date(invoice['due_date']),
        currency = _clean(invoice['currency_code']),
        status = _clean(invoice['status']),
        state = _clean(invoice['state']),
        additional = invoice['billing_kind'] == 'additional_fee',
        gross = _minor(invoice['gross_amount']),
        discount = _minor(invoice['discount_amount']),
        net = _minor(invoice['net_amount']),
        paid = _minor(invoice['paid_amount']);

  final String number;
  final String? logoSource, address, issuer;
  final List<String> phones, socialLinks;
  final String? institution,
      student,
      branch,
      year,
      issued,
      due,
      currency,
      status,
      state;
  final bool additional;
  final int? gross, discount, net, paid;

  bool get isPrintable => number.isNotEmpty;
  int? get remaining =>
      net == null || paid == null ? null : math.max(0, net! - paid!);
  String get filename =>
      'invoice-${number.replaceAll(RegExp(r'[^A-Za-z0-9_-]'), '_')}.pdf';

  static Object? _contact(Map<String, dynamic> invoice, String field) {
    final profile = invoice['print_contact'];
    return profile is Map ? profile[field] : null;
  }

  static List<String> _strings(Object? value) => value is List
      ? value
          .whereType<String>()
          .map((item) => item.trim())
          .where((item) => item.isNotEmpty)
          .toList()
      : const [];

  static String? _clean(Object? value) {
    final s = value?.toString().trim();
    return s == null || s.isEmpty ? null : s;
  }

  static String? _date(Object? value) =>
      RegExp(r'^\d{4}-\d{2}-\d{2}').stringMatch(value?.toString() ?? '');

  static int? _minor(Object? value) {
    final m = RegExp(r'^(-?)(\d{1,10})(?:\.(\d{1,2}))?$')
        .firstMatch(value?.toString().trim() ?? '');
    if (m == null) return null;
    return (m[1] == '-' ? -1 : 1) *
        (int.parse(m[2]!) * 100 + int.parse((m[3] ?? '').padRight(2, '0')));
  }
}

Future<Uint8List> buildInvoicePdf(
  InvoicePrintData invoice, {
  required bool arabic,
  required ByteData regularFont,
  required ByteData boldFont,
  PdfPageFormat format = PdfPageFormat.a4,
}) async {
  if (!invoice.isPrintable) throw ArgumentError('Invoice number is required');
  const forest = PdfColor.fromInt(0xFF1B4332);
  const moss = PdfColor.fromInt(0xFFE6EFEA);
  const cream = PdfColor.fromInt(0xFFFAF7F0);
  const ink = PdfColor.fromInt(0xFF1D2923);
  const muted = PdfColor.fromInt(0xFF5C6B63);
  final normal = pw.Font.ttf(regularFont);
  final bold = pw.Font.ttf(boldFont);
  final latin = pw.Font.helvetica();
  final latinBold = pw.Font.helveticaBold();
  final title = arabic ? 'فاتورة مدرسية' : 'School invoice';
  final align = arabic ? pw.TextAlign.right : pw.TextAlign.left;
  String t(String ar, String en) => arabic ? ar : en;
  final arabicText = RegExp(r'[\u0600-\u06ff\ufb50-\ufdff\ufe70-\ufeff]');

  pw.Text text(String value,
      {double size = 12,
      bool heavy = false,
      PdfColor color = ink,
      pw.TextAlign? alignment,
      bool forceLtr = false}) {
    final rtl = arabicText.hasMatch(value);
    return pw.Text(value,
        textDirection:
            rtl && !forceLtr ? pw.TextDirection.rtl : pw.TextDirection.ltr,
        textAlign: alignment ?? align,
        style: pw.TextStyle(
            font: rtl ? (heavy ? bold : normal) : (heavy ? latinBold : latin),
            fontFallback: [
              if (rtl) (heavy ? latinBold : latin) else (heavy ? bold : normal)
            ],
            color: color,
            fontSize: size));
  }

  pw.Widget row(String label, String value, {bool strong = false}) =>
      pw.Container(
        padding: const pw.EdgeInsets.symmetric(vertical: 7, horizontal: 12),
        decoration: pw.BoxDecoration(
            color: strong ? moss : PdfColors.white,
            border:
                const pw.Border(bottom: pw.BorderSide(color: moss, width: .5))),
        child: pw.Row(children: [
          pw.Expanded(
              child:
                  text(label, heavy: strong, color: strong ? forest : muted)),
          pw.SizedBox(width: 14),
          pw.Expanded(
              child: text(value,
                  heavy: true,
                  color: strong ? forest : ink,
                  alignment: arabic ? pw.TextAlign.left : pw.TextAlign.right)),
        ]),
      );

  String money(int? amount) {
    if (amount == null) return t('غير متاح', 'Unavailable');
    final abs = amount.abs();
    final whole = (abs ~/ 100)
        .toString()
        .replaceAllMapped(RegExp(r'\d(?=(?:\d{3})+$)'), (m) => '${m[0]},');
    final formatted =
        '${amount < 0 ? '-' : ''}$whole.${(abs % 100).toString().padLeft(2, '0')}';
    return invoice.currency == null
        ? formatted
        : '$formatted ${invoice.currency}';
  }

  final status = switch ((invoice.state, invoice.status)) {
    ('cancel', _) => t('ملغاة', 'Cancelled'),
    ('draft', _) => t('مسودة', 'Draft'),
    (_, 'paid') => t('مدفوعة', 'Paid'),
    (_, 'partial') => t('مدفوعة جزئياً', 'Partly paid'),
    (_, 'unpaid') => t('غير مدفوعة', 'Unpaid'),
    _ => null,
  };
  pw.MemoryImage? logo;
  final source = invoice.logoSource;
  // Render existing embedded branding without sending the invoice off-device.
  if (source != null &&
      source.length <= 2000000 &&
      RegExp(r'^data:image/(png|jpe?g|webp);base64,', caseSensitive: false)
          .hasMatch(source)) {
    try {
      logo = pw.MemoryImage(
          base64Decode(source.substring(source.indexOf(',') + 1)));
    } catch (_) {
      // Leave the logo slot visible if the stored image is missing or damaged.
    }
  }
  final unset = t('غير مسجل', 'Not provided');
  final safeLinks = invoice.socialLinks.where((link) {
    final uri = Uri.tryParse(link);
    return uri != null &&
        uri.scheme == 'https' &&
        uri.host.isNotEmpty &&
        uri.userInfo.isEmpty;
  }).toList(growable: false);

  pw.Widget footerLine(String label, pw.Widget value) => pw.Row(
        crossAxisAlignment: pw.CrossAxisAlignment.start,
        children: [
          pw.SizedBox(width: 146, child: text(label, size: 9, heavy: true)),
          pw.SizedBox(width: 10),
          pw.Expanded(child: value),
        ],
      );

  final doc = pw.Document(title: invoice.number);
  doc.addPage(pw.MultiPage(
    pageFormat: format,
    margin: const pw.EdgeInsets.all(32),
    textDirection: arabic ? pw.TextDirection.rtl : pw.TextDirection.ltr,
    footer: (_) => pw.Container(
      padding: const pw.EdgeInsets.all(10),
      color: cream,
      child: pw
          .Column(crossAxisAlignment: pw.CrossAxisAlignment.stretch, children: [
        footerLine(
            t('العنوان', 'Address'), text(invoice.address ?? unset, size: 9)),
        footerLine(
            t('أرقام الهاتف', 'Phone numbers'),
            invoice.phones.isEmpty
                ? text(unset, size: 9)
                : pw.Column(
                    crossAxisAlignment: pw.CrossAxisAlignment.stretch,
                    children: [
                      for (final phone in invoice.phones)
                        text(phone, size: 9, forceLtr: true),
                    ],
                  )),
        footerLine(
            t('التواصل الاجتماعي', 'Social media'),
            safeLinks.isEmpty
                ? text(unset, size: 9)
                : pw.Column(
                    crossAxisAlignment: pw.CrossAxisAlignment.stretch,
                    children: [
                        for (final link in safeLinks)
                          pw.UrlLink(
                              destination: link,
                              child: pw.Column(
                                crossAxisAlignment:
                                    pw.CrossAxisAlignment.stretch,
                                children: [
                                  for (var start = 0;
                                      start < link.length;
                                      start += 52)
                                    text(
                                        link.substring(start,
                                            math.min(start + 52, link.length)),
                                        size: 8.5,
                                        color: forest,
                                        forceLtr: true),
                                ],
                              )),
                      ])),
        footerLine(t('المحاسب الذي أصدر الفاتورة', 'Issued by'),
            text(invoice.issuer ?? unset, size: 9)),
        pw.SizedBox(height: 5),
        text(
            t('نسخة من الفاتورة، وليست إيصال دفع.',
                'Invoice copy. This is not a payment receipt.'),
            size: 9,
            color: muted),
      ]),
    ),
    build: (_) => [
      pw.Container(
        width: double.infinity,
        color: forest,
        padding: const pw.EdgeInsets.symmetric(vertical: 18, horizontal: 16),
        child: pw.Row(children: [
          pw.Container(
            width: 66,
            height: 58,
            color: PdfColors.white,
            padding: const pw.EdgeInsets.all(5),
            alignment: pw.Alignment.center,
            child: logo == null
                ? text(t('شعار المدرسة', 'School logo'),
                    size: 9, color: muted, alignment: pw.TextAlign.center)
                : pw.Image(logo, fit: pw.BoxFit.contain),
          ),
          pw.SizedBox(width: 14),
          pw.Expanded(
              child: pw.Column(
                  crossAxisAlignment: pw.CrossAxisAlignment.stretch,
                  children: [
                text(
                    invoice.institution ??
                        t('اسم المدرسة غير مسجل', 'School name not provided'),
                    size: 18,
                    heavy: true,
                    color: PdfColors.white),
                pw.SizedBox(height: 4),
                text(title, size: 22, heavy: true, color: PdfColors.white),
                text(t('رقم الفاتورة', 'Invoice number'),
                    size: 9, color: PdfColors.white),
                text(invoice.number,
                    size: 12, heavy: true, color: PdfColors.white),
              ])),
        ]),
      ),
      pw.SizedBox(height: 12),
      if (invoice.student case final student?)
        row(t('الطالب', 'Student'), student),
      if (invoice.branch case final branch?) row(t('الفرع', 'Branch'), branch),
      if (invoice.year case final year?)
        row(t('العام الدراسي', 'School year'), year),
      if (invoice.issued case final date?)
        row(t('تاريخ الإصدار', 'Issue date'), date),
      if (invoice.due case final date?)
        row(t('آخر موعد للدفع', 'Payment due'), date),
      if (invoice.additional)
        row(t('نوع الفاتورة', 'Invoice type'),
            t('رسوم إضافية', 'Additional fees')),
      if (status != null) row(t('حالة الفاتورة', 'Invoice status'), status),
      pw.SizedBox(height: 14),
      if (invoice.gross != null)
        row(t('المبلغ قبل الخصم', 'Amount before discount'),
            money(invoice.gross)),
      if (invoice.discount != null)
        row(t('الخصم', 'Discount'), money(invoice.discount)),
      row(t('إجمالي الفاتورة', 'Invoice total'), money(invoice.net)),
      row(t('المبلغ المدفوع', 'Paid'), money(invoice.paid)),
      row(t('المبلغ المتبقي', 'Remaining'), money(invoice.remaining),
          strong: true),
    ],
  ));
  return doc.save();
}
