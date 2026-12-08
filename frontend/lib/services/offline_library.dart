import 'dart:convert';
import 'dart:io';

import 'package:flutter_cache_manager/flutter_cache_manager.dart';
import 'package:path_provider/path_provider.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../models/audiobook.dart';
import '../models/content_item.dart';

/* Keeps the library on the phone, so opening the app doesn't wait for the
   server (which is far away, in the US):

   - the last book list, shown straight away while a fresh one loads;
   - each book opened (its pages), so it opens at once next time;
   - the default books - every page and picture - downloaded in the
     background after the list loads, so they are ready before they're
     tapped; for other books, just the cover.

   Pictures go in the same disk cache the picture widgets use
   (CachedNetworkImage), so a saved picture shows without a download.
   A saved book is replaced when the server says it changed (updated_at),
   and forgotten when it's edited or deleted here. Everything is per
   account and cleared on sign-out. Any storage error just means "not
   saved": the app then loads from the server as before. */
class OfflineLibrary {
  OfflineLibrary._();

  static Directory? _dir;

  static Future<Directory?> _folder() async {
    if (_dir != null) return _dir;
    try {
      final base = await getApplicationSupportDirectory();
      final prefs = await SharedPreferences.getInstance();
      // One folder per account, so a shared phone never mixes libraries.
      final who = prefs.getString('caregiver_id') ?? 'signed-out';
      final dir = Directory('${base.path}/library/$who');
      await dir.create(recursive: true);
      return _dir = dir;
    } catch (_) {
      return null;
    }
  }

  static Future<File?> _file(String name) async {
    final dir = await _folder();
    return dir == null ? null : File('${dir.path}/$name.json');
  }

  static Future<Object?> _read(String name) async {
    try {
      final f = await _file(name);
      if (f == null || !await f.exists()) return null;
      return jsonDecode(await f.readAsString());
    } catch (_) {
      return null;
    }
  }

  static Future<void> _write(String name, Object data) async {
    try {
      final f = await _file(name);
      await f?.writeAsString(jsonEncode(data));
    } catch (_) {}
  }

  // ---- The book list ----

  static Future<void> saveList(List<dynamic> rawItems) => _write('list', rawItems);

  /// The last book list saved, or null if none yet.
  static Future<List<ContentItem>?> list() async {
    final raw = await _read('list');
    if (raw is! List) return null;
    return raw.whereType<Map<String, dynamic>>().map(ContentItem.fromJson).toList();
  }

  // ---- Books ----

  static Future<void> saveBook(String id, Map<String, dynamic> raw) => _write('book_$id', raw);

  /// A saved book, or null if it was never opened or downloaded.
  static Future<Audiobook?> book(String id) async {
    final raw = await _read('book_$id');
    return raw is Map<String, dynamic> ? Audiobook.fromJson(raw) : null;
  }

  /// Forget a saved book (it was edited or deleted).
  static Future<void> forget(String id) async {
    try {
      final f = await _file('book_$id');
      if (f != null && await f.exists()) await f.delete();
    } catch (_) {}
  }

  /// A different account signed in: look in its own folder from now on.
  static void accountChanged() {
    _dir = null;
    _ready.clear();
  }

  /// Sign-out: drop this account's saved library.
  static Future<void> clear() async {
    try {
      final dir = await _folder();
      if (dir != null && await dir.exists()) await dir.delete(recursive: true);
    } catch (_) {}
    _dir = null;
    _ready.clear();
  }

  // ---- Downloading ahead ----

  static bool _downloading = false;
  // Books made ready this session (checked once per app run).
  static final Set<String> _ready = {};

  /* Download ahead, one at a time in the background: the default books
     first (pages and every picture), then the other books' covers.
     [fetchBook] gets a book from the server and saves it (DatabaseService
     passes its own call, so this file needn't know about it). */
  static Future<void> downloadAhead(
    List<ContentItem> items,
    Future<Audiobook?> Function(String id) fetchBook,
  ) async {
    if (_downloading) return;
    _downloading = true;
    try {
      final ordered = [
        ...items.where((b) => b.isDefault),
        ...items.where((b) => !b.isDefault),
      ];
      for (final item in ordered) {
        final id = item.audiobookId;
        if (id == null || item.status == 'processing' || _ready.contains(id)) continue;
        await _keepPicture(item.coverImage);
        if (item.isDefault) {
          var saved = await book(id);
          final outOfDate = saved == null ||
              (item.updatedAt != null &&
                  (saved.updatedAt == null || item.updatedAt!.isAfter(saved.updatedAt!)));
          if (outOfDate) saved = await fetchBook(id);
          for (final page in saved?.pages ?? const []) {
            await _keepPicture(page.image);
          }
          await _keepPicture(saved?.coverImage);
        }
        _ready.add(id);
      }
    } finally {
      _downloading = false;
    }
  }

  // Into the picture widgets' disk cache (a no-op if it's already there).
  static Future<void> _keepPicture(String? url) async {
    if (url == null || url.isEmpty) return;
    try {
      await DefaultCacheManager().getSingleFile(url);
    } catch (_) {}
  }
}
