import 'package:madar_ui/madar_ui.dart';
import 'package:flutter/material.dart';
import '../services/api_client.dart';

Future<bool> showChangePasswordDialog(BuildContext context, {bool forced = false}) async {
  final currentCtrl = TextEditingController();
  final newCtrl = TextEditingController();
  final confirmCtrl = TextEditingController();
  bool submitting = false;
  String? errorMsg;

  final result = await showDialog<bool>(
    context: context,
    barrierDismissible: !forced,
    builder: (ctx) => StatefulBuilder(
      builder: (ctx, setDialogState) => PopScope(
        canPop: !forced,
        child: AlertDialog(
          title: Text(forced ? 'تعيين كلمة المرور الجديدة (أول دخول)' : 'تغيير كلمة المرور'),
          content: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if (forced)
                  Container(
                    padding: const EdgeInsets.all(10),
                    margin: const EdgeInsets.only(bottom: 12),
                    decoration: BoxDecoration(
                      color: ReviewPalette.of(context).hrBg,
                      borderRadius: BorderRadius.circular(8),
                    ),
                    child: Text(
                      'عيّن كلمة مرور خاصة بيك قبل ما تستخدم النظام.',
                      style: TextStyle(fontSize: 12.5, color: ReviewPalette.of(context).hrFg),
                    ),
                  ),
                TextField(
                  controller: currentCtrl,
                  obscureText: true,
                  decoration: InputDecoration(
                    labelText: forced ? 'رمز الدعوة' : 'كلمة المرور الحالية',
                  ),
                ),
                const SizedBox(height: 10),
                TextField(
                  controller: newCtrl,
                  obscureText: true,
                  decoration: const InputDecoration(labelText: 'كلمة المرور الجديدة (12 حرف على الأقل)'),
                ),
                const SizedBox(height: 10),
                TextField(
                  controller: confirmCtrl,
                  obscureText: true,
                  decoration: const InputDecoration(labelText: 'تأكيد كلمة المرور الجديدة'),
                ),
                if (errorMsg != null) ...[
                  const SizedBox(height: 10),
                  Text(errorMsg!, style: TextStyle(color: ReviewPalette.of(context).error, fontSize: 12.5)),
                ],
              ],
            ),
          ),
          actions: [
            if (!forced)
              TextButton(
                onPressed: submitting ? null : () => Navigator.pop(ctx, false),
                child: const Text('إلغاء'),
              )
            else
              TextButton(
                onPressed: submitting ? null : () => Navigator.pop(ctx, false),
                child: const Text('تسجيل الخروج'),
              ),
            FilledButton(
              onPressed: submitting
                  ? null
                  : () async {
                      final curr = currentCtrl.text;
                      final next = newCtrl.text;
                      final conf = confirmCtrl.text;
                      if (curr.isEmpty || next.runes.length < 12) {
                        setDialogState(() => errorMsg = 'أدخل كلمة المرور الحالية وكلمة مرور جديدة من 12 حرف على الأقل.');
                        return;
                      }
                      if (next != conf) {
                        setDialogState(() => errorMsg = 'كلمتا المرور الجديدتان غير متطابقتين.');
                        return;
                      }
                      setDialogState(() {
                        submitting = true;
                        errorMsg = null;
                      });
                      try {
                        await ApiClient.instance.changePassword(
                          currentPassword: curr,
                          newPassword: next,
                          confirmPassword: conf,
                        );
                        if (forced) await ApiClient.instance.refreshMe().catchError((_) {});
                        if (ctx.mounted) Navigator.pop(ctx, true);
                      } catch (e) {
                        if (ctx.mounted) {
                          setDialogState(() {
                            submitting = false;
                            errorMsg = e.toString().replaceFirst('Exception: ', '');
                          });
                        }
                      }
                    },
              child: submitting
                  ? SizedBox(
                      height: 16,
                      width: 16,
                      child: CircularProgressIndicator(strokeWidth: 2, color: ReviewPalette.of(context).onPrimaryAction),
                    )
                  : const Text('حفظ كلمة المرور'),
            ),
          ],
        ),
      ),
    ),
  );

  currentCtrl.dispose();
  newCtrl.dispose();
  confirmCtrl.dispose();
  return result == true;
}
