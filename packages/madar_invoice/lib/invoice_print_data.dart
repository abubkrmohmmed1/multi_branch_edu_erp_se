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
      List<String>? socialLinks})
      : number = _clean(invoice['invoice_number']) ?? '',
        institution = _clean(institution),
        address = _clean(address ?? _contact(invoice, 'address')),
        phones =
            List.unmodifiable(phones ?? _strings(_contact(invoice, 'phones'))),
        socialLinks = List.unmodifiable(
            socialLinks ?? _strings(_contact(invoice, 'social_links'))),
        // This is the recorded issuer, not the current viewer or payment actor.
        issuer =
            invoice['state'] != 'draft' && invoice['issued_by_name'] is String
                ? _clean(invoice['issued_by_name'])
                : null,
        student = _clean(student ?? invoice['student_name']),
        branch = _clean(invoice['branch_name']) ?? _clean(branch),
        year = _clean(invoice['academic_year']),
        issued = _date(invoice['print_issued_on'] ?? invoice['created_at']),
        due = _date(invoice['due_date']),
        currency = _clean(invoice['currency_code']),
        status = _clean(invoice['status']),
        state = _clean(invoice['state']),
        additional = invoice['billing_kind'] == 'additional_fee',
        lines = _readLines(invoice['print_lines']),
        adjustments = _readAdjustments(invoice['print_adjustments']),
        baseGross =
            _minor(invoice['print_base_gross'] ?? invoice['gross_amount']),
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
  final List<InvoicePrintLine> lines;
  final List<InvoicePrintAdjustment> adjustments;
  final int? gross, baseGross, discount, net, paid;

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

  static List<InvoicePrintLine> _readLines(Object? input) {
    if (input is! List) return const [];
    final lines = <InvoicePrintLine>[];
    final seen = <String>{};
    for (final row in input) {
      if (row is! Map) return const [];
      final kind = row['kind'];
      final amount = _minor(row['amount']);
      if (kind is! String ||
          !InvoicePrintLine.kinds.contains(kind) ||
          amount == null ||
          !seen.add(kind)) return const [];
      lines.add(InvoicePrintLine(kind, amount));
    }
    return List.unmodifiable(lines);
  }

  static List<InvoicePrintAdjustment> _readAdjustments(Object? input) {
    if (input is! List) return const [];
    final result = <InvoicePrintAdjustment>[];
    for (final row in input.whereType<Map>()) {
      final kind = row['kind'];
      final amount = _minor(row['amount']);
      final label = _clean(row['label']);
      final date = _date(row['date']);
      if (kind is String &&
          const {'draft', 'initial', 'addition', 'credit'}.contains(kind) &&
          amount != null &&
          label != null &&
          (kind == 'credit' ? amount < 0 : amount > 0)) {
        result.add(InvoicePrintAdjustment(kind, label, date, amount));
      }
    }
    return List.unmodifiable(result);
  }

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

/// Immutable recorded components, each representing one fee charged.
class InvoicePrintLine {
  const InvoicePrintLine(this.kind, this.amount);

  static const kinds = {'tuition', 'transport', 'vat', 'additional_fee'};
  final String kind;
  final int amount;
}

class InvoicePrintAdjustment {
  const InvoicePrintAdjustment(this.kind, this.label, this.date, this.amount);

  final String kind, label;
  final String? date;
  final int amount;
}

typedef _FooterGroup = ({
  String label,
  List<String> values,
  bool ltr,
  bool links,
});

Future<Uint8List> buildInvoicePdf(
  InvoicePrintData invoice, {
  required bool arabic,
  required ByteData regularFont,
  required ByteData boldFont,
  PdfPageFormat format = PdfPageFormat.a4,
}) async {
  if (!invoice.isPrintable) throw ArgumentError('Invoice number is required');
  const forest = PdfColor.fromInt(0xFF1B4332);
  const cream = PdfColor.fromInt(0xFFFAF7F0);
  const ink = PdfColor.fromInt(0xFF1D2923);
  const muted = PdfColor.fromInt(0xFF5C6B63);
  final normal = pw.Font.ttf(regularFont);
  final bold = pw.Font.ttf(boldFont);
  final latin = pw.Font.helvetica();
  final latinBold = pw.Font.helveticaBold();
  const tableHeader = PdfColor.fromInt(0xFFD4E5E7);
  const rule = PdfColor.fromInt(0xFFB4C6C8);
  final title = arabic ? 'فاتورة' : 'Invoice';
  final align = arabic ? pw.TextAlign.right : pw.TextAlign.left;
  String t(String ar, String en) => arabic ? ar : en;
  final arabicText = RegExp(r'[\u0600-\u06ff\ufb50-\ufdff\ufe70-\ufeff]');

  pw.Text text(String value,
      {double size = 12,
      bool heavy = false,
      PdfColor color = ink,
      pw.TextAlign? alignment,
      bool forceLtr = false,
      bool oneLine = false}) {
    final rtl = arabicText.hasMatch(value);
    return pw.Text(value,
        textDirection:
            rtl && !forceLtr ? pw.TextDirection.rtl : pw.TextDirection.ltr,
        textAlign: alignment ?? align,
        maxLines: oneLine ? 1 : null,
        softWrap: !oneLine,
        style: pw.TextStyle(
            font: rtl ? (heavy ? bold : normal) : (heavy ? latinBold : latin),
            fontFallback: [
              if (rtl) (heavy ? latinBold : latin) else (heavy ? bold : normal)
            ],
            color: color,
            fontSize: size));
  }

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

  const footerSize = 7.8;
  const groupGap = 10.0;
  const labelGap = 3.0;
  const linkGap = 5.0;

  String singleLine(String value) =>
      value.replaceAll(RegExp(r'\s+'), ' ').trim();

  _FooterGroup group(
    String label,
    List<String> values, {
    bool ltr = false,
    bool links = false,
  }) =>
      (label: label, values: values, ltr: ltr, links: links);

  final contacts = [
    if (invoice.address case final address?)
      group(t('العنوان:', 'Address:'), [singleLine(address)]),
    if (invoice.phones.isNotEmpty)
      group(
        t('الهاتف:', 'Phone:'),
        invoice.phones.map(singleLine).toList(),
        ltr: true,
      ),
  ];
  final identity = [
    if (safeLinks.isNotEmpty)
      group(t('روابط:', 'Links:'), safeLinks, ltr: true, links: true),
    group(t('المحاسب:', 'Issued by:'), [singleLine(invoice.issuer ?? unset)]),
  ];
  if (contacts.isEmpty && safeLinks.isEmpty) {
    contacts.add(
      group('', [t('بيانات التواصل غير مسجلة', 'No contact details recorded')]),
    );
  }

  pw.Widget footer(pw.Context _) => pw.Container(
        padding: const pw.EdgeInsets.symmetric(horizontal: 8, vertical: 5),
        color: cream,
        child: pw.LayoutBuilder(
          builder: (context, constraints) {
            final width = constraints!.maxWidth;
            pw.Text small(
              String value, {
              bool ltr = false,
              bool label = false,
              bool link = false,
            }) =>
                text(
                  value,
                  size: footerSize,
                  forceLtr: ltr,
                  heavy: label,
                  color: link ? forest : (label ? muted : ink),
                  oneLine: true,
                );
            double measure(pw.Text item) {
              item.layout(context, const pw.BoxConstraints());
              return item.box!.width;
            }

            // The display URL may be shortened, but the PDF link keeps the full destination.
            String visibleLink(String link) =>
                link.substring('https://'.length);
            double labelWidth(_FooterGroup g) => g.label.isEmpty
                ? 0
                : measure(small(g.label, label: true)) + labelGap;
            double ideal(_FooterGroup g) =>
                labelWidth(g) +
                (g.links
                    ? g.values.fold<double>(
                          0,
                          (n, v) =>
                              n + measure(small(visibleLink(v), ltr: true)),
                        ) +
                        linkGap * (g.values.length - 1)
                    : measure(small(g.values.join(' / '), ltr: g.ltr)));

            String fit(String value, double budget, {bool ltr = false}) {
              double widthOf(String value) => measure(small(value, ltr: ltr));
              if (widthOf(value) <= budget) return value;
              const suffix = '...';
              if (widthOf(suffix) > budget) return '';
              final letters = value.runes.toList();
              var low = 0;
              var high = letters.length;
              while (low < high) {
                final middle = (low + high + 1) ~/ 2;
                final candidate = String.fromCharCodes(
                  letters.take(middle),
                ).trimRight();
                if (widthOf('$candidate$suffix') <= budget) {
                  low = middle;
                } else {
                  high = middle - 1;
                }
              }
              return '${String.fromCharCodes(letters.take(low)).trimRight()}$suffix';
            }

            pw.Widget cell(_FooterGroup g, double space) {
              final budget = math.max(0.0, space - labelWidth(g) - .2);
              final items = <pw.Widget>[];
              if (g.links) {
                final each = math.max(
                  0.0,
                  (budget - linkGap * (g.values.length - 1)) / g.values.length,
                );
                final showFullLabels = ideal(g) <= space;
                for (final (index, link) in g.values.indexed) {
                  if (items.isNotEmpty) items.add(pw.SizedBox(width: linkGap));
                  final full = visibleLink(link);
                  final display =
                      showFullLabels || measure(small(full, ltr: true)) <= each
                          ? full
                          : fit('${index + 1}. $full', each, ltr: true);
                  items.add(
                    pw.UrlLink(
                      destination: link,
                      child: small(display, ltr: true, link: true),
                    ),
                  );
                }
              } else {
                var value = g.ltr ? '...' : g.values.single;
                if (g.ltr) {
                  // Keep complete numbers where possible. Mark when some are left out.
                  for (var n = g.values.length; n > 0; n--) {
                    final more = n == g.values.length
                        ? ''
                        : ' (+${g.values.length - n})';
                    final candidate = '${g.values.take(n).join(' / ')}$more';
                    if (measure(small(candidate, ltr: true)) <= budget) {
                      value = candidate;
                      break;
                    }
                  }
                }
                items.add(small(fit(value, budget, ltr: g.ltr), ltr: g.ltr));
              }
              return pw.Row(
                mainAxisSize: pw.MainAxisSize.min,
                children: [
                  if (g.label.isNotEmpty) ...[
                    small(g.label, label: true),
                    pw.SizedBox(width: labelGap),
                  ],
                  ...items,
                ],
              );
            }

            pw.Widget line(List<_FooterGroup> groups, List<double> widths) =>
                pw.Row(
                  children: [
                    for (var i = 0; i < groups.length; i++) ...[
                      if (i != 0) pw.SizedBox(width: groupGap),
                      cell(groups[i], widths[i]),
                    ],
                  ],
                );
            List<double> twoWidths(List<_FooterGroup> groups) {
              if (groups.length == 1) return [width];
              final available = width - groupGap;
              final second = groups[1];
              // Reserve room for the first phone in full, even with a long address.
              final smallestSecond = second.ltr && !second.links
                  ? labelWidth(second) +
                      1 +
                      measure(small(
                          '${second.values.first}${second.values.length == 1 ? '' : ' (+${second.values.length - 1})'}',
                          ltr: true))
                  : 0.0;
              final first = math.min(
                math.min(ideal(groups[0]) + 1,
                    math.max(available * .55, available - ideal(second) - 1)),
                available - math.min(smallestSecond, available * .65),
              );
              return [first, available - first];
            }

            final all = [...contacts, ...identity];
            final fitWidths = all.map((g) => ideal(g) + 1).toList();
            if (fitWidths.reduce((a, b) => a + b) +
                    groupGap * (all.length - 1) <=
                width) {
              return line(all, fitWidths);
            }
            return pw.Column(
              crossAxisAlignment: pw.CrossAxisAlignment.stretch,
              children: [
                if (contacts.isNotEmpty) line(contacts, twoWidths(contacts)),
                if (contacts.isNotEmpty) pw.SizedBox(height: 2),
                line(identity, twoWidths(identity)),
              ],
            );
          },
        ),
      );

  String lineLabel(String kind) => switch (kind) {
        'tuition' => t('الرسوم الدراسية', 'Tuition'),
        'transport' => t('رسوم النقل', 'Transport'),
        'vat' => t('ضريبة القيمة المضافة', 'VAT'),
        _ => t('رسوم إضافية', 'Additional fee'),
      };
  final legacy = invoice.lines.isEmpty && !invoice.additional;
  final amounts = <({String label, int? amount, String? ref, String? date})>[
    if (invoice.lines.isNotEmpty)
      for (final line in invoice.lines)
        (
          label: lineLabel(line.kind),
          amount: line.amount,
          ref: null,
          date: null
        )
    else
      (
        label: invoice.additional
            ? lineLabel('additional_fee')
            : t('إجمالي الرسوم', 'School fees, aggregate'),
        amount: invoice.baseGross ?? invoice.net,
        ref: null,
        date: null,
      ),
    for (final item in invoice.adjustments)
      (
        label: switch (item.kind) {
          'addition' => '${t('إضافة', 'Added')}: ${item.label}',
          'credit' => t('إشعار دائن', 'Credit note'),
          _ => item.label,
        },
        amount: item.amount,
        ref: item.kind == 'credit' ? item.label : null,
        date: item.date,
      ),
  ];
  final headers = [
    t('م', 'No.'),
    t('اسم البند', 'Fee item'),
    t('المبلغ', 'Amount')
  ];
  const columns = [0.55, 4.0, 2.0];
  pw.TableRow tableRow(List<String> values,
      {bool heading = false, String? ref, String? date}) {
    final cells = [
      for (final (i, value) in values.indexed)
        pw.Padding(
          padding: const pw.EdgeInsets.symmetric(horizontal: 6, vertical: 8),
          child: i == 1 && (ref != null || date != null)
              ? pw.Column(
                  crossAxisAlignment: pw.CrossAxisAlignment.stretch,
                  children: [
                      text(value, size: 10),
                      pw.SizedBox(height: 2),
                      text(
                          [if (ref != null) ref, if (date != null) date]
                              .join('   |   '),
                          size: 8,
                          color: muted,
                          forceLtr: true),
                    ])
              : text(value,
                  size: heading ? 9 : 10,
                  heavy: heading || i == 2,
                  color: heading ? forest : ink,
                  alignment: i == 1 ? align : pw.TextAlign.center),
        ),
    ];
    return pw.TableRow(
      repeat: heading,
      decoration: heading ? const pw.BoxDecoration(color: tableHeader) : null,
      verticalAlignment: pw.TableCellVerticalAlignment.middle,
      children: arabic ? cells.reversed.toList() : cells,
    );
  }

  pw.Widget meta(String label, String value) => pw.Expanded(
        child: pw.Column(
            crossAxisAlignment: pw.CrossAxisAlignment.stretch,
            children: [
              text(label, size: 8, color: muted),
              pw.SizedBox(height: 2),
              text(value, size: 10, heavy: true),
            ]),
      );
  pw.Widget summary(String label, String value, {bool accent = false}) =>
      pw.Container(
        color: accent ? tableHeader : PdfColors.white,
        padding: const pw.EdgeInsets.symmetric(horizontal: 8, vertical: 5),
        child: pw.Row(children: [
          pw.Expanded(
              child: text(label,
                  size: 10, heavy: accent, color: accent ? forest : muted)),
          pw.SizedBox(width: 8),
          text(value, size: 10, heavy: true, color: accent ? forest : ink),
        ]),
      );

  final doc = pw.Document(title: invoice.number);
  doc.addPage(pw.MultiPage(
    pageFormat: format,
    margin: const pw.EdgeInsets.all(32),
    textDirection: arabic ? pw.TextDirection.rtl : pw.TextDirection.ltr,
    footer: footer,
    build: (_) => [
      pw.Row(crossAxisAlignment: pw.CrossAxisAlignment.center, children: [
        pw.Container(
          width: 67,
          height: 62,
          decoration: pw.BoxDecoration(border: pw.Border.all(color: rule)),
          padding: const pw.EdgeInsets.all(5),
          alignment: pw.Alignment.center,
          child: logo == null
              ? text(t('شعار المدرسة', 'School logo'),
                  size: 9, color: muted, alignment: pw.TextAlign.center)
              : pw.Image(logo, fit: pw.BoxFit.contain),
        ),
        pw.SizedBox(width: 16),
        pw.Expanded(
            child: pw.Column(
                crossAxisAlignment: pw.CrossAxisAlignment.stretch,
                children: [
              text(title, size: 29, heavy: true, color: forest),
              text(
                  invoice.institution ??
                      t('اسم المدرسة غير مسجل', 'School name not provided'),
                  size: 12,
                  heavy: true),
            ])),
        pw.SizedBox(width: 14),
        pw.Container(width: 77, height: 8, color: tableHeader),
      ]),
      if (invoice.state == 'draft')
        text(t('مسودة غير مرحّلة', 'Unposted draft'),
            size: 14, color: forest, heavy: true),
      pw.SizedBox(height: 12),
      pw.Container(height: 2, color: tableHeader),
      pw.SizedBox(height: 12),
      pw.Row(children: [
        meta(t('رقم الفاتورة', 'Invoice no.'), invoice.number),
        meta(t('تاريخ الإصدار', 'Issue date'), invoice.issued ?? unset),
        if (invoice.due case final date?)
          meta(t('آخر موعد للدفع', 'Payment due'), date),
      ]),
      pw.SizedBox(height: 10),
      if (invoice.student != null ||
          invoice.branch != null ||
          invoice.year != null)
        pw.Row(children: [
          if (invoice.student case final student?)
            meta(t('الطالب', 'Student'), student),
          if (invoice.branch case final branch?)
            meta(t('الفرع', 'Branch'), branch),
          if (invoice.year case final year?)
            meta(t('العام الدراسي', 'School year'), year),
        ]),
      pw.SizedBox(height: 18),
      pw.Table(
        border: const pw.TableBorder(
            horizontalInside: pw.BorderSide(color: rule, width: .65),
            bottom: pw.BorderSide(color: rule, width: .65)),
        columnWidths: {
          for (var i = 0; i < columns.length; i++)
            i: pw.FlexColumnWidth(
                arabic ? columns[columns.length - 1 - i] : columns[i])
        },
        children: [
          tableRow(headers, heading: true),
          for (final (index, item) in amounts.indexed)
            tableRow(['${index + 1}', item.label, money(item.amount)],
                ref: item.ref, date: item.date),
        ],
      ),
      if (legacy) ...[
        pw.SizedBox(height: 6),
        text(
            t('لم تُسجّل تفاصيل البنود لهذه الفاتورة.',
                'Item details were not recorded for this invoice.'),
            size: 8,
            color: muted),
      ],
      pw.SizedBox(height: 13),
      pw.Align(
        alignment: arabic ? pw.Alignment.centerLeft : pw.Alignment.centerRight,
        child: pw.SizedBox(
            width: 220,
            child: pw.Column(children: [
              if (invoice.discount != null && invoice.discount != 0)
                summary(t('الخصم', 'Discount'), money(invoice.discount)),
              summary(t('المجموع', 'Invoice total'), money(invoice.net),
                  accent: true),
              summary(t('المبلغ المدفوع', 'Paid'), money(invoice.paid)),
              summary(
                  t('المبلغ المتبقي', 'Remaining'), money(invoice.remaining),
                  accent: true),
            ])),
      ),
      pw.SizedBox(height: 13),
      if (invoice.gross != null &&
          invoice.net != null &&
          invoice.gross! - (invoice.discount ?? 0) != invoice.net)
        text(
            t('المجموع الحالي بحسب سجل الفاتورة بعد التسويات.',
                'Current total follows the recorded invoice after adjustments.'),
            size: 8,
            color: muted),
      if (status != null)
        text(t('حالة الفاتورة: $status', 'Status: $status'),
            size: 9, color: muted),
      pw.SizedBox(height: 5),
      text(
          t('نسخة من الفاتورة، وليست إيصال دفع.',
              'Invoice copy. This is not a payment receipt.'),
          size: 8,
          color: muted),
      pw.SizedBox(height: 22),
      pw.Align(
        alignment: arabic ? pw.Alignment.centerLeft : pw.Alignment.centerRight,
        child: pw.ConstrainedBox(
          constraints: const pw.BoxConstraints(maxWidth: 285),
          child: pw.Row(
            mainAxisSize: pw.MainAxisSize.min,
            crossAxisAlignment: pw.CrossAxisAlignment.start,
            children: [
              text(t('المحاسب المُصدِر:', 'Issued by:'), size: 10, heavy: true),
              pw.SizedBox(width: 7),
              pw.Flexible(
                child: text(
                  singleLine(invoice.issuer ?? unset),
                  size: 10,
                  color: invoice.issuer == null ? muted : ink,
                ),
              ),
            ],
          ),
        ),
      ),
    ],
  ));
  return doc.save();
}
