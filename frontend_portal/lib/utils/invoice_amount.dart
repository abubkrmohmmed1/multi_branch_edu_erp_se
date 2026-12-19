/// The invoice endpoint returns DECIMAL(12,2) numbers or numeric strings.
/// Keep exact minor units for display and form prefill. No payment rule changes.
final _decimal = RegExp(r'^(-?)(\d{1,10})(?:\.(\d{1,2}))?$');

int? invoiceMinorUnits(Object? amount) {
  final match = _decimal.firstMatch(amount?.toString().trim() ?? '');
  if (match == null) return null;
  final units = int.parse(match[2]!) * 100;
  final fraction = int.parse((match[3] ?? '').padRight(2, '0'));
  return (match[1] == '-' ? -1 : 1) * (units + fraction);
}

String formatInvoiceMinorUnits(int units, {bool group = false}) {
  final positive = units.abs();
  final whole = (positive ~/ 100).toString();
  final digits = group
      ? whole.replaceAllMapped(RegExp(r'\d(?=(?:\d{3})+$)'), (m) => '${m[0]},')
      : whole;
  final fraction = positive % 100;
  return '${units < 0 ? '-' : ''}$digits${fraction == 0 ? '' : '.${fraction.toString().padLeft(2, '0')}'}';
}

String invoiceBalancePrefill(Object? total, Object? paid) {
  final totalUnits = invoiceMinorUnits(total);
  final paidUnits = invoiceMinorUnits(paid);
  if (totalUnits == null || paidUnits == null) return '';
  return formatInvoiceMinorUnits(totalUnits - paidUnits);
}
