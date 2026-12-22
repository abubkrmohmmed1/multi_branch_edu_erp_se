import 'package:flutter/material.dart';

/// One navigation card for a department, a group of tasks, or a setup step.
class TaskCard extends StatelessWidget {
  const TaskCard({
    super.key,
    required this.icon,
    required this.title,
    required this.onTap,
    this.subtitle,
    this.accent,
    this.tint,
  });

  final IconData icon;
  final String title;
  final String? subtitle;
  final VoidCallback? onTap;
  final Color? accent;
  final Color? tint;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final dark = theme.brightness == Brightness.dark;
    final ink = onTap == null
        ? colors.onSurfaceVariant
        : dark
        ? colors.onSurface
        : accent ?? colors.primary;
    return Card(
      margin: EdgeInsets.zero,
      color: dark ? colors.surfaceContainer : colors.surface,
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: onTap,
        child: ConstrainedBox(
          constraints: const BoxConstraints(minHeight: 108),
          child: Padding(
            padding: const EdgeInsets.all(12),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Row(
                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                  children: [
                    DecoratedBox(
                      decoration: BoxDecoration(
                        color: dark
                            ? colors.surfaceContainerHighest
                            : tint ?? colors.primaryContainer,
                        borderRadius: BorderRadius.circular(10),
                      ),
                      child: Padding(
                        padding: const EdgeInsets.all(7),
                        child: Icon(icon, size: 19, color: ink),
                      ),
                    ),
                    const Icon(Icons.chevron_right, size: 19),
                  ],
                ),
                const SizedBox(height: 8),
                Text(
                  title,
                  style: theme.textTheme.titleSmall?.copyWith(
                    fontWeight: FontWeight.w800,
                    color: ink,
                  ),
                ),
                if (subtitle != null) ...[
                  const SizedBox(height: 3),
                  Text(subtitle!, style: theme.textTheme.bodySmall),
                ],
              ],
            ),
          ),
        ),
      ),
    );
  }
}

/// Cards wrap at the user's text scale; no fixed card height clips long labels.
class TaskCardGrid extends StatelessWidget {
  const TaskCardGrid({super.key, required this.children});
  final List<Widget> children;

  @override
  Widget build(BuildContext context) => LayoutBuilder(
    builder: (context, constraints) {
      const gap = 10.0;
      final largeText = MediaQuery.textScalerOf(context).scale(16) > 21;
      final width = constraints.maxWidth;
      final columns = largeText || width < 330
          ? 1
          : width >= 950
          ? 4
          : width >= 660
          ? 3
          : 2;
      final cardWidth = (width - (columns - 1) * gap) / columns;
      // Each row shares a height, but rows may grow to accommodate long labels.
      return Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          for (var start = 0; start < children.length; start += columns) ...[
            if (start > 0) const SizedBox(height: gap),
            IntrinsicHeight(
              child: Row(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  for (
                    var i = start;
                    i < start + columns && i < children.length;
                    i++
                  ) ...[
                    if (i > start) const SizedBox(width: gap),
                    SizedBox(width: cardWidth, child: children[i]),
                  ],
                ],
              ),
            ),
          ],
        ],
      );
    },
  );
}
