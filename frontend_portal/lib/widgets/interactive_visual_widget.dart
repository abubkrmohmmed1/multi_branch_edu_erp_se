import 'dart:convert';
import 'dart:math' as math;
import 'dart:typed_data';
import 'dart:ui' as ui;
import 'package:flutter/material.dart';
import 'package:flutter/rendering.dart';
import 'package:madar_ui/madar_ui.dart';
import '../utils/file_saver.dart';

/// Interactive Visual Curriculum Widget
/// Renders structured `interactive_json` diagrams (`cycle`, `timeline`,
/// `comparison`, `step_flow`, `anatomy_labels`) with CustomPaint connectors
/// and tap-to-reveal Arabic node details, as well as authenticated `raster`
/// illustrations with Arabic captions and interactive hotspot chips.
class InteractiveVisualWidget extends StatefulWidget {
  final String kind; // 'interactive_json' | 'raster'
  final String? titleAr;
  final String? captionAr;
  final Map<String, dynamic>? payload;
  final Uint8List? imageBytes;
  final Future<Uint8List> Function()? loadImageBytes;
  final Future<void> Function(String filename, List<int> bytes)? onExportPng;

  const InteractiveVisualWidget({
    super.key,
    required this.kind,
    this.titleAr,
    this.captionAr,
    this.payload,
    this.imageBytes,
    this.loadImageBytes,
    this.onExportPng,
  });

  /// Convenience constructor from a backend `lesson_visual_assets` or
  /// `ai_generations` map.
  factory InteractiveVisualWidget.fromAsset(
    Map<String, dynamic> asset, {
    Key? key,
    Uint8List? imageBytes,
    Future<Uint8List> Function()? loadImageBytes,
    Future<void> Function(String filename, List<int> bytes)? onExportPng,
  }) {
    Map<String, dynamic> decodePayload(dynamic raw) {
      if (raw is Map<String, dynamic>) return raw;
      if (raw is Map) return Map<String, dynamic>.from(raw);
      if (raw is String && raw.trim().isNotEmpty) {
        try {
          final decoded = jsonDecode(raw);
          if (decoded is Map) return Map<String, dynamic>.from(decoded);
        } catch (_) {}
      }
      return <String, dynamic>{};
    }

    final payload = decodePayload(asset['payload_json'] ?? asset['payload'] ?? asset['result_payload']);
    final rawKind = asset['kind']?.toString() ?? payload['kind']?.toString();
    final hasNodes = payload['nodes'] is List && (payload['nodes'] as List).isNotEmpty;
    final hasImage = imageBytes != null ||
        loadImageBytes != null ||
        asset['image_url'] != null ||
        payload['image_url'] != null ||
        payload['file_path'] != null;

    String resolvedKind;
    if (rawKind == 'interactive_json' || rawKind == 'diagram') {
      resolvedKind = 'interactive_json';
    } else if (rawKind == 'raster' || rawKind == 'illustration' || rawKind == 'visual_illustration') {
      resolvedKind = (!hasImage && hasNodes) ? 'interactive_json' : 'raster';
    } else {
      resolvedKind = (hasNodes || payload.containsKey('scene_type')) ? 'interactive_json' : 'raster';
    }

    return InteractiveVisualWidget(
      key: key,
      kind: resolvedKind,
      titleAr: asset['title']?.toString() ?? payload['title_ar']?.toString() ?? payload['title']?.toString(),
      captionAr: asset['caption_ar']?.toString() ?? payload['caption_ar']?.toString() ?? payload['summary_ar']?.toString(),
      payload: payload,
      imageBytes: imageBytes,
      loadImageBytes: loadImageBytes,
      onExportPng: onExportPng,
    );
  }

  @override
  State<InteractiveVisualWidget> createState() => _InteractiveVisualWidgetState();
}

class _InteractiveVisualWidgetState extends State<InteractiveVisualWidget> {
  ReviewPalette get _colors => ReviewPalette.of(context);
  Color get _forestGreen => _colors.forestPrimary;
  Color get _forestTint => _colors.forestTint;
  Color get _butterCream => _colors.canvas;
  Color get _academicGold => _colors.goldAccent;
  Color get _goldTint => _colors.goldTint;
  Color get _charcoal => _colors.textPrimary;
  Color get _muted => _colors.navySecondary;
  Color get _border => _colors.borderPrimary;
  Color get _surface => _colors.surface;
  Color get _onStrong => _colors.onPrimaryAction;
  Color get _onAccent => _colors.dark ? _colors.scheme.onTertiary : _charcoal;

  int? _selectedNodeIndex;
  int? _selectedHotspotIndex;
  Uint8List? _fetchedBytes;
  bool _loadingImage = false;
  String? _imageError;
  final GlobalKey _repaintKey = GlobalKey();
  bool _exportingPng = false;

  @override
  void initState() {
    super.initState();
    _fetchedBytes = widget.imageBytes;
    if (widget.kind == 'raster' &&
        _fetchedBytes == null &&
        widget.loadImageBytes != null) {
      _loadBytes();
    }
  }

  @override
  void didUpdateWidget(covariant InteractiveVisualWidget oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (widget.imageBytes != oldWidget.imageBytes && widget.imageBytes != null) {
      _fetchedBytes = widget.imageBytes;
    }
  }

  Future<void> _loadBytes() async {
    setState(() {
      _loadingImage = true;
      _imageError = null;
    });
    try {
      final bytes = await widget.loadImageBytes!();
      if (mounted) {
        setState(() {
          _fetchedBytes = bytes;
          _loadingImage = false;
        });
      }
    } catch (e) {
      if (mounted) {
        setState(() {
          _imageError = e.toString().replaceFirst('Exception: ', '');
          _loadingImage = false;
        });
      }
    }
  }

  IconData _resolveIcon(String? key) {
    return switch (key) {
      'science' || 'atom' || 'lab' => Icons.science_outlined,
      'history' || 'time' || 'clock' => Icons.history_edu_outlined,
      'compare' || 'balance' => Icons.balance_outlined,
      'book' || 'read' => Icons.menu_book_outlined,
      'bulb' || 'idea' => Icons.lightbulb_outline,
      'leaf' || 'bio' || 'plant' => Icons.eco_outlined,
      'math' || 'calc' => Icons.calculate_outlined,
      'target' || 'focus' => Icons.track_changes_outlined,
      'check' || 'done' => Icons.check_circle_outline,
      _ => Icons.hub_outlined,
    };
  }

  Color _resolveAccent(String? token, int index) {
    if (token == 'gold' || token == 'secondary') return _academicGold;
    if (token == 'green' || token == 'primary') return _forestGreen;
    return index.isEven ? _forestGreen : _academicGold;
  }

  Future<void> _exportDiagramAsPng(String? title) async {
    if (_exportingPng) return;
    setState(() => _exportingPng = true);
    try {
      final boundary = _repaintKey.currentContext?.findRenderObject() as RenderRepaintBoundary?;
      if (boundary == null) {
        throw Exception('تعذر العثور على المخطط للتصدير');
      }
      final image = await boundary.toImage(pixelRatio: 3.0);
      final byteData = await image.toByteData(format: ui.ImageByteFormat.png);
      if (byteData == null) {
        throw Exception('تعذر تحويل المخطط إلى صورة PNG');
      }
      final pngBytes = byteData.buffer.asUint8List();
      final rawTitle = (title != null && title.trim().isNotEmpty) ? title.trim() : 'diagram';
      final safeTitle = rawTitle.replaceAll(RegExp(r'[^\w\u0600-\u06FF\-]+'), '_');
      final filename = '$safeTitle.png';
      if (widget.onExportPng != null) {
        await widget.onExportPng!(filename, pngBytes);
      } else {
        final saved = await saveBytesFile(filename, pngBytes);
        if (mounted) {
          ScaffoldMessenger.of(context).showSnackBar(
            SnackBar(content: Text('تم حفظ الصورة: $saved')),
          );
        }
      }
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text('تعذر تصدير الصورة: ${e.toString().replaceFirst('Exception: ', '')}')),
        );
      }
    } finally {
      if (mounted) {
        setState(() => _exportingPng = false);
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    return Directionality(
      textDirection: TextDirection.rtl,
      child: RepaintBoundary(
        key: _repaintKey,
        child: Container(
          decoration: BoxDecoration(
            color: _butterCream,
            borderRadius: BorderRadius.circular(14),
            border: Border.all(color: _border, width: 1.2),
          ),
          padding: const EdgeInsets.all(14),
          child: widget.kind == 'raster' ? _buildRasterView() : _buildInteractiveDiagram(),
        ),
      ),
    );
  }

  Widget _buildHeader(String? title, String? subtitle, {String? badge}) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Row(
          children: [
            Container(
              padding: const EdgeInsets.all(6),
              decoration: BoxDecoration(
                color: _forestGreen,
                borderRadius: BorderRadius.circular(8),
              ),
              child: Icon(
                widget.kind == 'raster' ? Icons.image_outlined : Icons.account_tree_outlined,
                color: _onStrong,
                size: 18,
              ),
            ),
            const SizedBox(width: 8),
            Expanded(
              child: Text(
                (title != null && title.isNotEmpty) ? title : 'محتوى بصري تفاعلي',
                style: TextStyle(
                  fontSize: 15.5,
                  fontWeight: FontWeight.w800,
                  color: _charcoal,
                ),
              ),
            ),
            if (badge != null && badge.isNotEmpty)
              Container(
                padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
                decoration: BoxDecoration(
                  color: _goldTint,
                  borderRadius: BorderRadius.circular(20),
                  border: Border.all(color: _academicGold),
                ),
                child: Text(
                  badge,
                  style: TextStyle(
                    fontSize: 11,
                    fontWeight: FontWeight.w700,
                    color: _forestGreen,
                  ),
                ),
              ),
            if (widget.kind != 'raster') ...[
              const SizedBox(width: 6),
              IconButton(
                onPressed: _exportingPng ? null : () => _exportDiagramAsPng(title),
                tooltip: 'تصدير كصورة PNG',
                visualDensity: VisualDensity.compact,
                icon: _exportingPng
                    ? SizedBox(
                        width: 16,
                        height: 16,
                        child: CircularProgressIndicator(strokeWidth: 2, color: _forestGreen),
                      )
                    : Icon(Icons.download_outlined, color: _forestGreen, size: 20),
              ),
            ],
          ],
        ),
        if (subtitle != null && subtitle.isNotEmpty) ...[
          const SizedBox(height: 6),
          Text(
            subtitle,
            style: TextStyle(fontSize: 12.5, color: _muted, height: 1.4),
          ),
        ],
      ],
    );
  }

  // ---------------------------------------------------------------------------
  // RASTER ILLUSTRATION + ARABIC CAPTION + HOTSPOT CHIPS
  // ---------------------------------------------------------------------------
  Widget _buildRasterView() {
    final payload = widget.payload ?? const {};
    final title = widget.titleAr ?? payload['title_ar']?.toString() ?? payload['title']?.toString();
    final caption = widget.captionAr ?? payload['caption_ar']?.toString() ?? payload['summary_ar']?.toString() ?? '';
    final rawHotspots = payload['hotspots'] as List? ?? const [];
    final hotspots = rawHotspots.map((h) {
      if (h is Map) return Map<String, dynamic>.from(h);
      return <String, dynamic>{'label_ar': h.toString(), 'detail_ar': ''};
    }).toList();

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        _buildHeader(title, null, badge: 'رسم توضيحي'),
        const SizedBox(height: 10),
        ClipRRect(
          borderRadius: BorderRadius.circular(12),
          child: Container(
            constraints: const BoxConstraints(minHeight: 160, maxHeight: 300),
            color: _surface,
            child: _loadingImage
                ? Center(
                    child: Padding(
                      padding: EdgeInsets.all(28),
                      child: CircularProgressIndicator(color: _forestGreen),
                    ),
                  )
                : _imageError != null
                    ? Center(
                        child: Padding(
                          padding: const EdgeInsets.all(16),
                          child: Column(
                            mainAxisSize: MainAxisSize.min,
                            children: [
                              Icon(Icons.broken_image_outlined, color: _muted, size: 34),
                              const SizedBox(height: 6),
                              Text(_imageError!, style: TextStyle(fontSize: 12, color: _muted)),
                              if (widget.loadImageBytes != null) ...[
                                const SizedBox(height: 8),
                                TextButton.icon(
                                  onPressed: _loadBytes,
                                  icon: const Icon(Icons.refresh, size: 16),
                                  label: const Text('إعادة تحميل الصورة'),
                                ),
                              ],
                            ],
                          ),
                        ),
                      )
                    : _fetchedBytes != null
                        ? InteractiveViewer(
                            minScale: 0.8,
                            maxScale: 3.0,
                            child: Image.memory(
                              _fetchedBytes!,
                              fit: BoxFit.contain,
                              width: double.infinity,
                            ),
                          )
                        : Container(
                            padding: const EdgeInsets.all(20),
                            alignment: Alignment.center,
                            child: Column(
                              mainAxisSize: MainAxisSize.min,
                              children: [
                                Icon(Icons.auto_awesome, color: _academicGold, size: 32),
                                SizedBox(height: 6),
                                Text(
                                  'معاينة وصفية للرسم التوضيحي (سيتم عرض الصورة المولدة فور توفرها)',
                                  textAlign: TextAlign.center,
                                  style: TextStyle(fontSize: 12, color: _muted),
                                ),
                              ],
                            ),
                          ),
          ),
        ),
        if (caption.isNotEmpty) ...[
          const SizedBox(height: 10),
          Container(
            padding: const EdgeInsets.all(10),
            decoration: BoxDecoration(
              color: _surface,
              borderRadius: BorderRadius.circular(10),
              border: Border.all(color: _border),
            ),
            child: Text(
              caption,
              style: TextStyle(fontSize: 13, color: _charcoal, height: 1.45),
            ),
          ),
        ],
        if (hotspots.isNotEmpty) ...[
          const SizedBox(height: 10),
          Text(
            'نقاط التفاعل والشرح (اضغط على أي عنصر):',
            style: TextStyle(fontSize: 12, fontWeight: FontWeight.w700, color: _forestGreen),
          ),
          const SizedBox(height: 6),
          Wrap(
            spacing: 8,
            runSpacing: 6,
            children: List.generate(hotspots.length, (i) {
              final h = hotspots[i];
              final label = (h['label_ar'] ?? h['title_ar'] ?? h['label'] ?? 'عنصر ${i + 1}').toString();
              final selected = _selectedHotspotIndex == i;
              return ChoiceChip(
                label: Text(label),
                selected: selected,
                selectedColor: _forestGreen,
                backgroundColor: _surface,
                side: BorderSide(color: selected ? _forestGreen : _academicGold),
                labelStyle: TextStyle(
                  color: selected ? _onStrong : _charcoal,
                  fontWeight: FontWeight.w600,
                  fontSize: 12.5,
                ),
                onSelected: (_) => setState(() {
                  _selectedHotspotIndex = selected ? null : i;
                }),
              );
            }),
          ),
          if (_selectedHotspotIndex != null && _selectedHotspotIndex! < hotspots.length) ...[
            const SizedBox(height: 8),
            _buildDetailBox(
              title: (hotspots[_selectedHotspotIndex!]['label_ar'] ??
                      hotspots[_selectedHotspotIndex!]['title_ar'] ??
                      '')
                  .toString(),
              detail: (hotspots[_selectedHotspotIndex!]['detail_ar'] ??
                      hotspots[_selectedHotspotIndex!]['description_ar'] ??
                      hotspots[_selectedHotspotIndex!]['explanation'] ??
                      'عنصر توضيحي ضمن الرسم')
                  .toString(),
            ),
          ],
        ],
      ],
    );
  }

  // ---------------------------------------------------------------------------
  // INTERACTIVE JSON DIAGRAMS (cycle | timeline | comparison | step_flow | anatomy_labels)
  // ---------------------------------------------------------------------------
  Widget _buildInteractiveDiagram() {
    final payload = widget.payload ?? const {};
    final rawScene = payload['scene_type']?.toString() ?? 'step_flow';
    final sceneType = switch (rawScene) {
      'cycle' || 'timeline' || 'comparison' || 'step_flow' || 'anatomy_labels' => rawScene,
      _ => 'step_flow',
    };
    final title = widget.titleAr ?? payload['title_ar']?.toString() ?? payload['title']?.toString();
    final summary = payload['summary_ar']?.toString() ?? widget.captionAr;
    final nodes = (payload['nodes'] as List? ?? const [])
        .whereType<Map>()
        .map((e) => Map<String, dynamic>.from(e))
        .toList();
    final edges = (payload['edges'] as List? ?? const [])
        .whereType<Map>()
        .map((e) => Map<String, dynamic>.from(e))
        .toList();

    final sceneBadge = switch (sceneType) {
      'cycle' => 'دورة مترابطة',
      'timeline' => 'خط زمني',
      'comparison' => 'مقارنة تفاعلية',
      'anatomy_labels' => 'تشريح ومكونات',
      _ => 'خطوات متسلسلة',
    };

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        _buildHeader(title, summary, badge: sceneBadge),
        const SizedBox(height: 10),
        if (nodes.isEmpty)
          Text(
            'لا توجد عقد تفاعلية للعرض.',
            style: TextStyle(fontSize: 12.5, color: _muted),
          )
        else ...[
          Text(
            'اضغط على أي بطاقة لعرض الشرح التفصيلي:',
            style: TextStyle(fontSize: 11.5, fontWeight: FontWeight.w600, color: _forestGreen),
          ),
          const SizedBox(height: 8),
          switch (sceneType) {
            'cycle' => _buildCycleLayout(nodes, edges),
            'timeline' => _buildTimelineLayout(nodes),
            'comparison' => _buildComparisonLayout(nodes),
            'anatomy_labels' => _buildAnatomyLayout(nodes),
            _ => _buildStepFlowLayout(nodes, edges),
          },
          if (_selectedNodeIndex != null && _selectedNodeIndex! < nodes.length) ...[
            const SizedBox(height: 10),
            _buildSelectedNodeDetail(nodes[_selectedNodeIndex!], edges),
          ],
        ],
      ],
    );
  }

  Widget _buildNodeCard(Map<String, dynamic> node, int index, {bool compact = false}) {
    final isSelected = _selectedNodeIndex == index;
    final accent = _resolveAccent(node['color_token']?.toString(), index);
    final title = (node['title_ar'] ??
            node['label_ar'] ??
            node['title'] ??
            node['label'] ??
            node['name'] ??
            'عنصر ${index + 1}')
        .toString();
    final subtitle = (node['subtitle_ar'] ?? node['group'] ?? node['subtitle'] ?? '').toString();

    return InkWell(
      borderRadius: BorderRadius.circular(12),
      onTap: () => setState(() {
        _selectedNodeIndex = isSelected ? null : index;
      }),
      child: AnimatedContainer(
        duration: const Duration(milliseconds: 180),
        padding: EdgeInsets.symmetric(horizontal: compact ? 10 : 12, vertical: compact ? 8 : 10),
        decoration: BoxDecoration(
          color: isSelected ? _forestGreen : _surface,
          borderRadius: BorderRadius.circular(12),
          border: Border.all(
            color: isSelected ? _academicGold : accent.withOpacity(0.55),
            width: isSelected ? 2 : 1.2,
          ),
          boxShadow: [
            BoxShadow(
              color: Colors.black.withOpacity(0.04),
              blurRadius: 4,
              offset: const Offset(0, 2),
            ),
          ],
        ),
        child: Row(
          mainAxisSize: compact ? MainAxisSize.min : MainAxisSize.max,
          children: [
            CircleAvatar(
              radius: compact ? 13 : 15,
              backgroundColor: isSelected ? _academicGold : _forestTint,
              child: Icon(
                _resolveIcon(node['icon_key']?.toString()),
                size: compact ? 15 : 17,
                color: isSelected ? _onAccent : _forestGreen,
              ),
            ),
            const SizedBox(width: 8),
            Flexible(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                mainAxisSize: MainAxisSize.min,
                children: [
                  Text(
                    title,
                    style: TextStyle(
                      fontWeight: FontWeight.w700,
                      fontSize: compact ? 12.5 : 13.5,
                      color: isSelected ? _onStrong : _charcoal,
                    ),
                  ),
                  if (subtitle.isNotEmpty)
                    Text(
                      subtitle,
                      maxLines: 2,
                      overflow: TextOverflow.ellipsis,
                      style: TextStyle(
                        fontSize: 11.5,
                        color: isSelected ? _butterCream : _muted,
                      ),
                    ),
                ],
              ),
            ),
            if (!compact)
              Icon(
                isSelected ? Icons.keyboard_arrow_up : Icons.touch_app_outlined,
                size: 16,
                color: isSelected ? _academicGold : _muted,
              ),
          ],
        ),
      ),
    );
  }

  Widget _buildCycleLayout(List<Map<String, dynamic>> nodes, List<Map<String, dynamic>> edges) {
    return Column(
      children: [
        SizedBox(
          height: 220,
          child: LayoutBuilder(
            builder: (context, constraints) {
              final w = constraints.maxWidth;
              final h = constraints.maxHeight;
              final cx = w / 2;
              final cy = h / 2;
              final rx = math.max(60.0, w * 0.34);
              final ry = math.max(55.0, h * 0.34);
              final count = nodes.length;

              return Stack(
                alignment: Alignment.center,
                children: [
                  CustomPaint(
                    size: Size(w, h),
                    painter: _CycleConnectorPainter(
                      count: count,
                      rx: rx,
                      ry: ry,
                      lineColor: _academicGold,
                    ),
                  ),
                  Container(
                    padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
                    decoration: BoxDecoration(
                      color: _forestTint,
                      borderRadius: BorderRadius.circular(20),
                      border: Border.all(color: _forestGreen.withOpacity(0.3)),
                    ),
                    child: Text(
                      'دورة مستمرة',
                      style: TextStyle(fontSize: 11, fontWeight: FontWeight.w700, color: _forestGreen),
                    ),
                  ),
                  ...List.generate(count, (i) {
                    final angle = -math.pi / 2 + (2 * math.pi * i / count);
                    final dx = cx + rx * math.cos(angle);
                    final dy = cy + ry * math.sin(angle);
                    final isSelected = _selectedNodeIndex == i;
                    return Positioned(
                      left: (dx - 64).clamp(0.0, math.max(0.0, w - 128)),
                      top: (dy - 22).clamp(0.0, math.max(0.0, h - 44)),
                      width: 128,
                      child: InkWell(
                        borderRadius: BorderRadius.circular(10),
                        onTap: () => setState(() {
                          _selectedNodeIndex = isSelected ? null : i;
                        }),
                        child: Container(
                          padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 6),
                          decoration: BoxDecoration(
                            color: isSelected ? _forestGreen : _surface,
                            borderRadius: BorderRadius.circular(10),
                            border: Border.all(
                              color: isSelected ? _academicGold : _forestGreen,
                              width: isSelected ? 2 : 1.1,
                            ),
                          ),
                          child: Text(
                            (nodes[i]['title_ar'] ?? nodes[i]['label_ar'] ?? nodes[i]['title'] ?? '${i + 1}').toString(),
                            textAlign: TextAlign.center,
                            maxLines: 2,
                            overflow: TextOverflow.ellipsis,
                            style: TextStyle(
                              fontSize: 11.5,
                              fontWeight: FontWeight.w700,
                              color: isSelected ? _onStrong : _charcoal,
                            ),
                          ),
                        ),
                      ),
                    );
                  }),
                ],
              );
            },
          ),
        ),
        if (edges.isNotEmpty) ...[
          const SizedBox(height: 6),
          Wrap(
            spacing: 6,
            runSpacing: 4,
            children: edges
                .where((e) => (e['label_ar']?.toString() ?? '').isNotEmpty)
                .map((e) => Chip(
                      visualDensity: VisualDensity.compact,
                      backgroundColor: _goldTint,
                      label: Text(
                        e['label_ar'].toString(),
                        style: TextStyle(fontSize: 11, color: _charcoal),
                      ),
                    ))
                .toList(),
          ),
        ],
      ],
    );
  }

  Widget _buildTimelineLayout(List<Map<String, dynamic>> nodes) {
    return Column(
      children: List.generate(nodes.length, (i) {
        final isLast = i == nodes.length - 1;
        return IntrinsicHeight(
          child: Row(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              SizedBox(
                width: 28,
                child: CustomPaint(
                  painter: _TimelineRailPainter(
                    isFirst: i == 0,
                    isLast: isLast,
                    isSelected: _selectedNodeIndex == i,
                    railColor: _academicGold,
                    dotColor: _forestGreen,
                  ),
                ),
              ),
              const SizedBox(width: 6),
              Expanded(
                child: Padding(
                  padding: EdgeInsets.only(bottom: isLast ? 0 : 10),
                  child: _buildNodeCard(nodes[i], i),
                ),
              ),
            ],
          ),
        );
      }),
    );
  }

  Widget _buildComparisonLayout(List<Map<String, dynamic>> nodes) {
    final left = <MapEntry<int, Map<String, dynamic>>>[];
    final right = <MapEntry<int, Map<String, dynamic>>>[];
    for (int i = 0; i < nodes.length; i++) {
      final side = nodes[i]['side']?.toString();
      if (side == 'right' || side == 'b' || (side == null && i.isOdd)) {
        right.add(MapEntry(i, nodes[i]));
      } else {
        left.add(MapEntry(i, nodes[i]));
      }
    }

    return Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Expanded(
          child: Column(
            children: left
                .map((e) => Padding(
                      padding: const EdgeInsets.only(bottom: 8),
                      child: _buildNodeCard(e.value, e.key),
                    ))
                .toList(),
          ),
        ),
        SizedBox(
          width: 20,
          height: math.max(left.length, right.length) * 68.0,
          child: CustomPaint(
            painter: _VerticalDividerPainter(color: _academicGold),
          ),
        ),
        Expanded(
          child: Column(
            children: right
                .map((e) => Padding(
                      padding: const EdgeInsets.only(bottom: 8),
                      child: _buildNodeCard(e.value, e.key),
                    ))
                .toList(),
          ),
        ),
      ],
    );
  }

  Widget _buildAnatomyLayout(List<Map<String, dynamic>> nodes) {
    return Column(
      children: [
        Container(
          width: double.infinity,
          padding: const EdgeInsets.all(12),
          decoration: BoxDecoration(
            color: _forestTint,
            borderRadius: BorderRadius.circular(12),
            border: Border.all(color: _forestGreen.withOpacity(0.35)),
          ),
          child: Wrap(
            spacing: 8,
            runSpacing: 8,
            alignment: WrapAlignment.center,
            children: List.generate(nodes.length, (i) => _buildNodeCard(nodes[i], i, compact: true)),
          ),
        ),
      ],
    );
  }

  Widget _buildStepFlowLayout(List<Map<String, dynamic>> nodes, List<Map<String, dynamic>> edges) {
    return Column(
      children: List.generate(nodes.length, (i) {
        final isLast = i == nodes.length - 1;
        String? edgeLabel;
        final nodeId = nodes[i]['id']?.toString();
        if (nodeId != null) {
          final match = edges.where((e) => e['from']?.toString() == nodeId).toList();
          if (match.isNotEmpty) {
            edgeLabel = match.first['label_ar']?.toString();
          }
        }
        return Column(
          children: [
            _buildNodeCard(nodes[i], i),
            if (!isLast)
              SizedBox(
                height: 26,
                width: double.infinity,
                child: CustomPaint(
                  painter: _DownArrowPainter(color: _academicGold),
                  child: edgeLabel != null && edgeLabel.isNotEmpty
                      ? Center(
                          child: Container(
                            padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 1),
                            color: _butterCream,
                            child: Text(
                              edgeLabel,
                              style: TextStyle(fontSize: 10.5, fontWeight: FontWeight.w600, color: _muted),
                            ),
                          ),
                        )
                      : null,
                ),
              ),
          ],
        );
      }),
    );
  }

  Widget _buildSelectedNodeDetail(Map<String, dynamic> node, List<Map<String, dynamic>> edges) {
    final title = (node['title_ar'] ?? node['label_ar'] ?? node['title'] ?? '').toString();
    final detail = (node['detail_ar'] ??
            node['description_ar'] ??
            node['description'] ??
            node['detail'] ??
            node['subtitle_ar'] ??
            '')
        .toString();
    final nodeId = node['id']?.toString();
    final relatedEdges = nodeId == null
        ? const <Map<String, dynamic>>[]
        : edges.where((e) => e['from']?.toString() == nodeId || e['to']?.toString() == nodeId).toList();

    return _buildDetailBox(
      title: title,
      detail: detail.isNotEmpty ? detail : 'اضغط على عقدة أخرى لمقارنة التفاصيل.',
      extra: relatedEdges
          .map((e) => e['label_ar']?.toString() ?? '')
          .where((s) => s.isNotEmpty)
          .join(' • '),
    );
  }

  Widget _buildDetailBox({required String title, required String detail, String? extra}) {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: _goldTint,
        borderRadius: BorderRadius.circular(10),
        border: Border.all(color: _academicGold),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Icon(Icons.info_outline, size: 16, color: _forestGreen),
              const SizedBox(width: 6),
              Expanded(
                child: Text(
                  title,
                  style: TextStyle(fontWeight: FontWeight.w800, fontSize: 13.5, color: _forestGreen),
                ),
              ),
            ],
          ),
          const SizedBox(height: 4),
          Text(
            detail,
            style: TextStyle(fontSize: 12.5, color: _charcoal, height: 1.45),
          ),
          if (extra != null && extra.isNotEmpty) ...[
            const SizedBox(height: 4),
            Text(
              'العلاقات: $extra',
              style: TextStyle(fontSize: 11.5, fontWeight: FontWeight.w600, color: _muted),
            ),
          ],
        ],
      ),
    );
  }
}

class _CycleConnectorPainter extends CustomPainter {
  final int count;
  final double rx;
  final double ry;
  final Color lineColor;

  _CycleConnectorPainter({
    required this.count,
    required this.rx,
    required this.ry,
    required this.lineColor,
  });

  @override
  void paint(Canvas canvas, Size size) {
    if (count < 2) return;
    final paint = Paint()
      ..color = lineColor
      ..style = PaintingStyle.stroke
      ..strokeWidth = 2.0;

    final rect = Rect.fromCenter(
      center: Offset(size.width / 2, size.height / 2),
      width: rx * 2,
      height: ry * 2,
    );
    canvas.drawOval(rect, paint);
  }

  @override
  bool shouldRepaint(covariant _CycleConnectorPainter oldDelegate) =>
      oldDelegate.count != count || oldDelegate.rx != rx || oldDelegate.ry != ry || oldDelegate.lineColor != lineColor;
}

class _TimelineRailPainter extends CustomPainter {
  final bool isFirst;
  final bool isLast;
  final bool isSelected;
  final Color railColor;
  final Color dotColor;

  _TimelineRailPainter({
    required this.isFirst,
    required this.isLast,
    required this.isSelected,
    required this.railColor,
    required this.dotColor,
  });

  @override
  void paint(Canvas canvas, Size size) {
    final cx = size.width / 2;
    final cy = 22.0;
    final linePaint = Paint()
      ..color = railColor
      ..strokeWidth = 2.2;

    if (!isFirst) {
      canvas.drawLine(Offset(cx, 0), Offset(cx, cy), linePaint);
    }
    if (!isLast) {
      canvas.drawLine(Offset(cx, cy), Offset(cx, size.height), linePaint);
    }

    canvas.drawCircle(
      Offset(cx, cy),
      isSelected ? 7.5 : 6.0,
      Paint()..color = isSelected ? railColor : dotColor,
    );
    canvas.drawCircle(
      Offset(cx, cy),
      2.5,
      Paint()..color = Colors.white,
    );
  }

  @override
  bool shouldRepaint(covariant _TimelineRailPainter oldDelegate) =>
      oldDelegate.isSelected != isSelected || oldDelegate.isLast != isLast ||
      oldDelegate.isFirst != isFirst || oldDelegate.railColor != railColor ||
      oldDelegate.dotColor != dotColor;
}

class _VerticalDividerPainter extends CustomPainter {
  final Color color;
  _VerticalDividerPainter({required this.color});

  @override
  void paint(Canvas canvas, Size size) {
    final paint = Paint()
      ..color = color.withOpacity(0.6)
      ..strokeWidth = 1.6;
    canvas.drawLine(
      Offset(size.width / 2, 4),
      Offset(size.width / 2, size.height - 4),
      paint,
    );
  }

  @override
  bool shouldRepaint(covariant _VerticalDividerPainter oldDelegate) => oldDelegate.color != color;
}

class _DownArrowPainter extends CustomPainter {
  final Color color;
  _DownArrowPainter({required this.color});

  @override
  void paint(Canvas canvas, Size size) {
    final cx = size.width / 2;
    final paint = Paint()
      ..color = color
      ..strokeWidth = 2.0
      ..style = PaintingStyle.stroke;

    canvas.drawLine(Offset(cx, 0), Offset(cx, size.height - 5), paint);
    final path = Path()
      ..moveTo(cx - 5, size.height - 9)
      ..lineTo(cx, size.height - 3)
      ..lineTo(cx + 5, size.height - 9);
    canvas.drawPath(path, paint);
  }

  @override
  bool shouldRepaint(covariant _DownArrowPainter oldDelegate) => oldDelegate.color != color;
}
