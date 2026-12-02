import 'package:flutter/material.dart';

/// Wraps [child] and briefly flashes a coloured background whenever [value]
/// changes — green when the new value is numerically higher than the last
/// one seen, red when lower, amber when it changed but isn't a plain number
/// (e.g. a range like "320+").
///
/// Give the call site's own item a stable [key] (e.g. `ValueKey(itemKey)`)
/// wherever it sits in a list, so Flutter keeps this widget's State across
/// unrelated rebuilds (the spot-price screens redraw on every 15s poll even
/// when nothing changed) — without that, this widget can't tell a real price
/// change apart from just being rebuilt fresh.
class PriceFlash extends StatefulWidget {
  final String value;
  final Widget child;
  final BorderRadius? borderRadius;
  final EdgeInsetsGeometry? padding;

  const PriceFlash({
    super.key,
    required this.value,
    required this.child,
    this.borderRadius,
    this.padding,
  });

  @override
  State<PriceFlash> createState() => _PriceFlashState();
}

class _PriceFlashState extends State<PriceFlash>
    with SingleTickerProviderStateMixin {
  late final AnimationController _controller;
  Animation<Color?> _colorAnim = const AlwaysStoppedAnimation(Colors.transparent);
  String? _lastValue;

  static const _up = Color(0xFF2E7D32);
  static const _down = Color(0xFFC62828);
  static const _neutralChange = Color(0xFFFFA000);

  @override
  void initState() {
    super.initState();
    _lastValue = widget.value;
    _controller = AnimationController(
      vsync: this,
      duration: const Duration(milliseconds: 1100),
    );
  }

  @override
  void didUpdateWidget(covariant PriceFlash oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (widget.value != _lastValue) {
      _flash(_colorFor(_lastValue, widget.value));
      _lastValue = widget.value;
    }
  }

  Color _colorFor(String? previous, String next) {
    final prevNum = _toNumber(previous);
    final nextNum = _toNumber(next);
    if (prevNum == null || nextNum == null) return _neutralChange;
    if (nextNum > prevNum) return _up;
    if (nextNum < prevNum) return _down;
    return _neutralChange;
  }

  double? _toNumber(String? raw) {
    if (raw == null) return null;
    final cleaned = raw.replaceAll(RegExp(r'[^0-9.\-]'), '');
    return cleaned.isEmpty ? null : double.tryParse(cleaned);
  }

  void _flash(Color color) {
    _colorAnim = ColorTween(
      begin: color.withValues(alpha: 0.32),
      end: Colors.transparent,
    ).animate(CurvedAnimation(parent: _controller, curve: Curves.easeOut));
    _controller.forward(from: 0);
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return AnimatedBuilder(
      animation: _controller,
      builder: (context, _) {
        return Container(
          padding: widget.padding,
          decoration: BoxDecoration(
            color: _colorAnim.value,
            borderRadius: widget.borderRadius ?? BorderRadius.circular(6),
          ),
          child: widget.child,
        );
      },
    );
  }
}
