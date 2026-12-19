import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:pdf/pdf.dart';
import 'package:printing/printing.dart';

import 'invoice_print_data.dart';
export 'invoice_print_data.dart' show InvoicePrintData;

enum _Output { print, share }

class InvoicePrintButton extends StatefulWidget {
  const InvoicePrintButton({super.key, required this.invoice});

  final InvoicePrintData invoice;

  @override
  State<InvoicePrintButton> createState() => _InvoicePrintButtonState();
}

class _InvoicePrintButtonState extends State<InvoicePrintButton> {
  bool _busy = false;

  Future<void> _chooseOutput() async {
    final invoice = widget.invoice;
    final arabic = Localizations.localeOf(context).languageCode == 'ar';
    String t(String ar, String en) => arabic ? ar : en;
    final output = await showDialog<_Output>(
      context: context,
      builder: (dialogContext) => AlertDialog(
        title: Text(t('طباعة الفاتورة أو حفظها', 'Print or save invoice')),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(invoice.number, textDirection: TextDirection.ltr),
            const SizedBox(height: 8),
            Text(t('نسخة من الفاتورة، وليست إيصال دفع.',
                'Invoice copy. This is not a payment receipt.')),
          ],
        ),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(dialogContext),
              child: Text(t('إلغاء', 'Cancel'))),
          OutlinedButton(
              onPressed: () => Navigator.pop(dialogContext, _Output.share),
              child: Text(t('حفظ أو مشاركة PDF', 'Save or share PDF'))),
          FilledButton(
              onPressed: () => Navigator.pop(dialogContext, _Output.print),
              child: Text(t('طباعة', 'Print'))),
        ],
      ),
    );
    if (output == null || !mounted) return;
    setState(() => _busy = true);
    try {
      // The web print/download paths use a local Blob. The plugin's web
      // info() loads PDF.js from a public CDN, which these actions do not need.
      if (!kIsWeb) {
        final info = await Printing.info();
        if (output == _Output.print ? !info.canPrint : !info.canShare) {
          if (mounted) {
            ScaffoldMessenger.of(context).showSnackBar(SnackBar(
                content: Text(t('هذا الخيار غير متاح على جهازك.',
                    'This option is not available on your device.'))));
          }
          return;
        }
      }
      final regular = await rootBundle
          .load('packages/madar_invoice/assets/NotoSansArabic-Regular.ttf');
      final bold = await rootBundle
          .load('packages/madar_invoice/assets/NotoSansArabic-Bold.ttf');
      if (!mounted) return;
      Future<Uint8List> pdf(PdfPageFormat format) => buildInvoicePdf(invoice,
          arabic: arabic, regularFont: regular, boldFont: bold, format: format);
      if (output == _Output.print) {
        await Printing.layoutPdf(name: invoice.filename, onLayout: pdf);
      } else {
        final bytes = await pdf(PdfPageFormat.a4);
        if (!mounted) return;
        final renderBox = context.findRenderObject();
        final position = renderBox is RenderBox && renderBox.hasSize
            ? renderBox.localToGlobal(Offset.zero) & renderBox.size
            : null;
        await Printing.sharePdf(
            bytes: bytes, filename: invoice.filename, bounds: position);
      }
    } catch (_) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(SnackBar(
            content: Text(t('تعذّر تجهيز نسخة الفاتورة. حاول مرة أخرى.',
                'Could not prepare the invoice copy. Please try again.'))));
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final arabic = Localizations.localeOf(context).languageCode == 'ar';
    return TextButton.icon(
      key: const Key('invoice-print-action'),
      onPressed: _busy || !widget.invoice.isPrintable ? null : _chooseOutput,
      icon: _busy
          ? const SizedBox.square(
              dimension: 16, child: CircularProgressIndicator(strokeWidth: 2))
          : const Icon(Icons.print_outlined, size: 19),
      label: Text(arabic ? 'طباعة / PDF' : 'Print / PDF'),
    );
  }
}
