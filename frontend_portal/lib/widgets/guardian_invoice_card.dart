import 'dart:math' as math;

import 'package:flutter/material.dart';
import 'package:madar_ui/madar_ui.dart';

import '../utils/invoice_amount.dart';

/// Read-only presentation of the existing portal invoice. The API owns the
/// amounts and status; the notice action still uses the existing invoice flow.
class GuardianInvoiceCard extends StatelessWidget {
  const GuardianInvoiceCard({
    super.key,
    required this.invoice,
    required this.showCurrency,
    required this.onBankakNotice,
    this.printAction,
  });

  final Map<String, dynamic> invoice;
  final bool showCurrency;
  final VoidCallback onBankakNotice;
  final Widget? printAction;

  static String _format(BuildContext context, int? units) => units == null
      ? tr(context, 'غير متاح', 'Unavailable')
      : formatInvoiceMinorUnits(units, group: true);

  @override
  Widget build(BuildContext context) {
    final palette = ReviewPalette.of(context);
    final currency = invoice['currency_code']?.toString().trim() ?? '';
    final status = invoice['status'];
    final paid = status == 'paid';
    final label = switch (status) {
      'paid' => tr(context, 'مدفوعة', 'Paid'),
      'partial' => tr(context, 'دُفع جزء منها', 'Partly paid'),
      'unpaid' => tr(context, 'غير مدفوعة', 'Unpaid'),
      _ => null,
    };
    final net = invoiceMinorUnits(invoice['net_amount']);
    final paidAmount = invoiceMinorUnits(invoice['paid_amount']);
    final balance = net == null || paidAmount == null
        ? null
        : math.max(0, net - paidAmount);
    final emphasized = balance != null && balance > 0;
    final number = invoice['invoice_number']?.toString() ?? tr(context, 'غير متاح', 'Unavailable');
    final numberStyle = Theme.of(context)
        .textTheme
        .titleMedium
        ?.copyWith(fontWeight: FontWeight.w800);

    return Card(
      margin: EdgeInsets.zero,
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            LayoutBuilder(builder: (context, constraints) {
              final numberText = Text(number,
                  textDirection: TextDirection.ltr,
                  textAlign: Directionality.of(context) == TextDirection.rtl ? TextAlign.right : TextAlign.left,
                  style: numberStyle);
              final painter = TextPainter(
                text: TextSpan(text: number, style: numberStyle),
                textDirection: TextDirection.ltr,
                textScaler: MediaQuery.textScalerOf(context),
              )..layout();
              // Reserve the icon and the status column. If the ID cannot fit,
              // give it the card's full width instead of breaking it into short rows.
              final inline = painter.width <=
                  (label == null
                      ? constraints.maxWidth - 48
                      : (constraints.maxWidth - 56) / 2);
              painter.dispose();
              return Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Row(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Container(
                        padding: const EdgeInsets.all(8),
                        decoration: BoxDecoration(
                          color: palette.financeBg,
                          borderRadius: BorderRadius.circular(12),
                        ),
                        child: Icon(
                          Icons.receipt_long_outlined,
                          color: palette.financeFg,
                        ),
                      ),
                      const SizedBox(width: 8),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              showCurrency && currency.isNotEmpty
                                  ? tr(context, 'فاتورة ($currency)', 'Invoice ($currency)')
                                  : tr(context, 'فاتورة', 'Invoice'),
                            ),
                            if (inline) numberText,
                          ],
                        ),
                      ),
                      if (label != null) ...[
                        const SizedBox(width: 8),
                        Flexible(
                          child: Container(
                            padding: const EdgeInsets.symmetric(
                              horizontal: 7,
                              vertical: 5,
                            ),
                            decoration: BoxDecoration(
                              color: paid
                                  ? palette.forestTint
                                  : palette.goldTint,
                              borderRadius: BorderRadius.circular(8),
                            ),
                            child: Text(
                              label,
                              style: TextStyle(
                                fontSize: 11,
                                fontWeight: FontWeight.w700,
                                color: paid
                                    ? palette.forestPrimary
                                    : palette.dark ? palette.financeFg : const Color(0xFF674A19),
                              ),
                            ),
                          ),
                        ),
                      ],
                    ],
                  ),
                  if (!inline) ...[const SizedBox(height: 6), numberText],
                ],
              );
            }),
            const Divider(height: 18),
            _amountRow(context, tr(context, 'مبلغ الفاتورة', 'Total'), net),
            _amountRow(context, tr(context, 'المدفوع', 'Paid'), paidAmount),
            _amountRow(context, tr(context, 'المتبقي', 'Remaining'), balance, emphasize: emphasized),
            if (!paid) ...[
              const SizedBox(height: 8),
              FilledButton.icon(
                onPressed: onBankakNotice,
                icon: const Icon(
                  Icons.account_balance_wallet_outlined,
                  size: 19,
                ),
                label: Text(tr(context, 'إبلاغ عن تحويل بنكك', 'Bankak notice')),
              ),
            ],
            if (printAction != null) ...[
              const SizedBox(height: 8),
              printAction!,
            ],
          ],
        ),
      ),
    );
  }

  Widget _amountRow(BuildContext context, String label, int? amount, {bool emphasize = false}) {
    final palette = ReviewPalette.of(context);
    return Container(
        decoration: emphasize
            ? BoxDecoration(
                color: palette.forestTint,
                borderRadius: BorderRadius.circular(8),
              )
            : null,
        padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 4),
        child: Row(
          children: [
            Expanded(
              child: Text(
                label,
                style: TextStyle(
                  fontWeight: FontWeight.w700,
                  color: palette.textPrimary,
                ),
              ),
            ),
            const SizedBox(width: 8),
            Expanded(
              child: Text(
                _format(context, amount),
                textDirection:
                    amount == null ? Directionality.of(context) : TextDirection.ltr,
                textAlign: Directionality.of(context) == TextDirection.rtl ? TextAlign.left : TextAlign.right,
                style: TextStyle(
                  fontSize: emphasize ? 18 : 15,
                  fontWeight: FontWeight.w800,
                  color:
                      emphasize ? palette.forestPrimary : palette.textPrimary,
                ),
              ),
            ),
          ],
        ),
      );
  }
}
