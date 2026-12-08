import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';

import '../config/app_config.dart';
import '../models/ai_suggestion.dart';
import '../models/audiobook.dart';
import '../models/book_recommendation.dart';
import '../models/caregiver.dart';
import '../models/child_profile.dart';
import '../models/content_item.dart';
import '../models/content_summary.dart';
import '../models/music_track.dart';
import '../models/insights_overview.dart';
import '../models/user_settings.dart';
import '../models/community/chat_message.dart';
import '../models/community/community_invite.dart';
import '../models/community/contact_settings.dart';
import '../models/community/conversation.dart';
import '../models/community/friend_update.dart';
import '../models/community/hub_comment.dart';
import '../models/community/hub_post.dart';
import '../models/community/member.dart';
import 'api_service.dart';
import 'offline_library.dart';

class DatabaseService {
  DatabaseService._();

  static const String baseUrl = AppConfig.databaseApiUrl;
  static const Duration _timeout = Duration(seconds: 30);

  // Keys used in SharedPreferences.
  static const String kSessionToken = 'session_token';
  static const String kSessionExpires = 'session_expires';
  static const String kCaregiverId = 'caregiver_id';
  static const String kCaregiverName = 'caregiver_name';
  static const String kCaregiverEmail = 'caregiver_email';
  static const String kCaregiverMobile = 'caregiver_mobile';

  // shared helpers

  static Future<bool> _hasNetworkConnection() async {
    try {
      final result = await InternetAddress.lookup('google.com');
      return result.isNotEmpty && result.first.rawAddress.isNotEmpty;
    } on SocketException catch (_) {
      return false;
    } catch (_) {
      return false;
    }
  }

  static Map<String, String> _headers({String? sessionToken}) {
    final headers = <String, String>{
      'Content-Type': 'application/json',
      'Accept': 'application/json',
    };
    if (sessionToken != null && sessionToken.isNotEmpty) {
      headers['Authorization'] = 'Bearer $sessionToken';
    }
    return headers;
  }

  static Future<String?> _currentToken() async {
    final prefs = await SharedPreferences.getInstance();
    return prefs.getString(kSessionToken);
  }

  static Future<ApiResponse> _post(
    String path, {
    Map<String, dynamic>? body,
    bool requireAuth = true,
    Duration? timeout,
  }) async {
    if (!await _hasNetworkConnection()) {
      return ApiResponse.failure(
        'No internet connection. Please check your network settings.',
        error: 'NO_CONNECTIVITY',
      );
    }

    try {
      final token = requireAuth ? await _currentToken() : null;
      if (requireAuth && (token == null || token.isEmpty)) {
        return ApiResponse.failure('Not signed in', error: 'NO_SESSION');
      }

      final response = await http
          .post(
            Uri.parse('$baseUrl$path'),
            headers: _headers(sessionToken: token),
            body: jsonEncode(body ?? {}),
          )
          .timeout(timeout ?? _timeout);

      if (response.body.isEmpty) {
        return ApiResponse.failure('Empty response', error: 'EMPTY_BODY');
      }

      final decoded = jsonDecode(response.body);
      if (decoded is! Map<String, dynamic>) {
        return ApiResponse.failure('Unexpected response shape', error: 'BAD_SHAPE');
      }
      return ApiResponse.fromBackend(decoded);
    } on TimeoutException {
      return ApiResponse.failure('Request timed out', error: 'TIMEOUT');
    } on SocketException {
      return ApiResponse.failure('Network error', error: 'NETWORK_ERROR');
    } catch (e) {
      return ApiResponse.failure('Network error: $e', error: 'UNKNOWN');
    }
  }

  // auth

  static Future<ApiResponse> register({
    required String name,
    required String pin,
    String? email,
    String? mobileNumber,
    String? deviceId,
    String? deviceName,
    String accountType = 'caregiver', // or 'independent'
    int? age, // the teenager's age, for an independent account
  }) async {
    final resp = await _post('/auth/register', requireAuth: false, body: {
      'name': name,
      'pin': pin,
      'account_type': accountType,
      'age': ?age,
      if (email != null && email.isNotEmpty) 'email': email,
      if (mobileNumber != null && mobileNumber.isNotEmpty)
        'mobile_number': mobileNumber,
      'device_id': ?deviceId,
      'device_name': ?deviceName,
    });
    if (resp.success) await _persistSession(resp);
    return resp;
  }

  static Future<ApiResponse> loginWithPin({
    required String pin,
    String? email,
    String? mobileNumber,
    // An account made without email signs in with its name.
    String? name,
    String? deviceId,
    String? deviceName,
    String? fcmToken,
  }) async {
    final resp = await _post('/auth/login', requireAuth: false, body: {
      'pin': pin,
      if (email != null && email.isNotEmpty) 'email': email,
      if (mobileNumber != null && mobileNumber.isNotEmpty)
        'mobile_number': mobileNumber,
      if (name != null && name.isNotEmpty) 'name': name,
      'device_id': ?deviceId,
      'device_name': ?deviceName,
      'fcm_token': ?fcmToken,
    });
    if (resp.success) await _persistSession(resp);
    return resp;
  }

  static Future<ApiResponse> logout() async {
    final resp = await _post('/auth/logout');
    await OfflineLibrary.clear(); // before the account id is forgotten
    await _clearSession();
    return resp;
  }

  static Future<Caregiver?> me() async {
    final resp = await _post('/auth/me');
    if (resp.success && resp.data is Map<String, dynamic>) {
      return Caregiver.fromJson(resp.data as Map<String, dynamic>);
    }
    return null;
  }

  static Future<void> _persistSession(ApiResponse resp) async {
    if (resp.data is! Map<String, dynamic>) return;
    final data = resp.data as Map<String, dynamic>;
    final prefs = await SharedPreferences.getInstance();
    if (data['session_token'] != null) {
      await prefs.setString(kSessionToken, data['session_token'].toString());
    }
    if (data['session_expires'] != null) {
      await prefs.setString(kSessionExpires, data['session_expires'].toString());
    }
    final caregiver = data['caregiver'];
    if (caregiver is Map<String, dynamic>) {
      await prefs.setString(kCaregiverId, caregiver['caregiver_id']?.toString() ?? '');
      OfflineLibrary.accountChanged();
      await prefs.setString(kCaregiverName, caregiver['name']?.toString() ?? '');
      if (caregiver['email'] != null) {
        await prefs.setString(kCaregiverEmail, caregiver['email'].toString());
      }
      if (caregiver['mobile_number'] != null) {
        await prefs.setString(kCaregiverMobile, caregiver['mobile_number'].toString());
      }
    }
  }

  static Future<void> _clearSession() async {
    final prefs = await SharedPreferences.getInstance();
    await prefs.remove(kSessionToken);
    await prefs.remove(kSessionExpires);
    await prefs.remove(kCaregiverId);
    await prefs.remove(kCaregiverName);
    await prefs.remove(kCaregiverEmail);
    await prefs.remove(kCaregiverMobile);
  }

  static Future<bool> isLoggedIn() async {
    final token = await _currentToken();
    return token != null && token.isNotEmpty;
  }

  static Future<bool> verifyCurrentPin(String pin) async {
    final resp = await _post('/auth/verify-pin', body: {'pin': pin});
    return resp.success;
  }

  // settings

  static Future<ApiResponse> getSettings() async {
    final resp = await _post('/settings/');
    if (resp.success && resp.data is Map<String, dynamic>) {
      return ApiResponse.fromBackend(
        {
          'status': 'SUCCESS',
          'message': resp.message,
        },
        data: UserSettings.fromJson(resp.data as Map<String, dynamic>),
      );
    }
    return resp;
  }

  static Future<ApiResponse> updateSettings(UserSettings settings) async {
    final resp = await _post('/settings/update', body: settings.toJson());
    if (resp.success && resp.data is Map<String, dynamic>) {
      return ApiResponse.fromBackend(
        {
          'status': 'SUCCESS',
          'message': resp.message,
        },
        data: UserSettings.fromJson(resp.data as Map<String, dynamic>),
      );
    }
    return resp;
  }

  static Future<ApiResponse> changePin({
    required String currentPin,
    required String newPin,
  }) {
    return _post('/settings/change-pin', body: {
      'current_pin': currentPin,
      'new_pin': newPin,
    });
  }

  // Per-child narration & sensory/playback settings.
  static Future<ApiResponse> getChildSettings(String childId) async {
    final resp = await _post('/child-profiles/$childId/settings');
    if (resp.success && resp.data is Map<String, dynamic>) {
      return ApiResponse(
        success: true,
        message: resp.message,
        data: UserSettings.fromJson(resp.data as Map<String, dynamic>),
      );
    }
    return resp;
  }

  static Future<ApiResponse> updateChildSettings(
    String childId,
    UserSettings settings,
  ) async {
    final resp = await _post(
      '/child-profiles/$childId/settings/update',
      body: settings.toJson(),
    );
    if (resp.success && resp.data is Map<String, dynamic>) {
      return ApiResponse(
        success: true,
        message: resp.message,
        data: UserSettings.fromJson(resp.data as Map<String, dynamic>),
      );
    }
    return resp;
  }

  // child profiles

  static Future<ApiResponse> listChildProfiles() async {
    final resp = await _post('/child-profiles/');
    if (resp.success && resp.data is List) {
      final profiles = (resp.data as List)
          .whereType<Map<String, dynamic>>()
          .map(ChildProfile.fromJson)
          .toList();
      return ApiResponse(success: true, message: resp.message, data: profiles);
    }
    return resp;
  }

  static Future<ApiResponse> createChildProfile({
    required String name,
    required int age,
    required String avatarEmoji,
    required String avatarColorHex,
    String? favoriteGenre,
  }) async {
    final resp = await _post('/child-profiles/create', body: {
      'name': name,
      'age': age,
      'avatar_emoji': avatarEmoji,
      'avatar_color': avatarColorHex,
      'favorite_genre': ?favoriteGenre,
    });
    if (resp.success && resp.data is Map<String, dynamic>) {
      return ApiResponse(
        success: true,
        message: resp.message,
        data: ChildProfile.fromJson(resp.data as Map<String, dynamic>),
      );
    }
    return resp;
  }

  static Future<ApiResponse> updateChildProfile(String childId, Map<String, dynamic> patch) {
    return _post('/child-profiles/$childId/update', body: patch);
  }

  static Future<ApiResponse> deleteChildProfile(String childId) {
    return _post('/child-profiles/$childId/delete');
  }

  // audiobooks

  /* A book with its pages. Saved on the phone each time (OfflineLibrary),
     and the saved copy is used when the server can't be reached. */
  static Future<ApiResponse> getAudiobookData(String audiobookId) async {
    final resp = await _post('/audiobooks/$audiobookId');
    if (resp.success && resp.data is Map<String, dynamic>) {
      final raw = resp.data as Map<String, dynamic>;
      await OfflineLibrary.saveBook(audiobookId, raw);
      return ApiResponse(
        success: true,
        message: resp.message,
        data: Audiobook.fromJson(raw),
      );
    }
    final saved = await OfflineLibrary.book(audiobookId);
    if (saved != null) {
      return ApiResponse(success: true, message: 'Saved copy', data: saved);
    }
    return resp;
  }

  /* A book from the phone if it's saved there (instant), else from the
     server. When it came from the phone, it is fetched again quietly in the
     background so the next open has any changes. */
  static Future<ApiResponse> getAudiobookQuick(String audiobookId) async {
    final saved = await OfflineLibrary.book(audiobookId);
    if (saved == null) return getAudiobookData(audiobookId);
    getAudiobookData(audiobookId).ignore();
    return ApiResponse(success: true, message: 'Saved copy', data: saved);
  }

  /// The book list last saved on the phone (shown while a fresh one loads).
  static Future<List<ContentItem>?> savedContentList() => OfflineLibrary.list();

  // content management

  static Future<ApiResponse> getContentSummary() async {
    final resp = await _post('/content/summary');
    if (resp.success && resp.data is Map<String, dynamic>) {
      return ApiResponse(
        success: true,
        message: resp.message,
        data: ContentSummary.fromJson(resp.data as Map<String, dynamic>),
      );
    }
    return resp;
  }

  static Future<ApiResponse> getContentList({
    String? filterType,
    String? search,
    String? category,
    String? ageGroup,
    String? language, // 'en' or 'ms' - narrows the library to one language
  }) async {
    final resp = await _post('/content/list', body: {
      'filter_type': ?filterType,
      if (search != null && search.isNotEmpty) 'search': search,
      if (category != null && category.isNotEmpty) 'category': category,
      if (ageGroup != null && ageGroup.isNotEmpty) 'age_group': ageGroup,
      if (language != null && language.isNotEmpty) 'language': language,
    });
    final whole = filterType == null &&
        (search ?? '').isEmpty &&
        (category ?? '').isEmpty &&
        (ageGroup ?? '').isEmpty &&
        (language ?? '').isEmpty;
    if (resp.success && resp.data is Map<String, dynamic>) {
      final items = (resp.data as Map<String, dynamic>)['items'];
      final list = items is List
          ? items
              .whereType<Map<String, dynamic>>()
              .map(ContentItem.fromJson)
              .toList()
          : <ContentItem>[];
      if (whole && items is List) {
        // Keep it on the phone, and get the default books ready in the background.
        await OfflineLibrary.saveList(items);
        OfflineLibrary.downloadAhead(list, (id) async {
          final book = await getAudiobookData(id);
          return book.data is Audiobook ? book.data as Audiobook : null;
        }).ignore();
      }
      return ApiResponse(success: true, message: resp.message, data: list);
    }
    // No connection: the list saved last time.
    if (whole) {
      final saved = await OfflineLibrary.list();
      if (saved != null) {
        return ApiResponse(success: true, message: 'Saved copy', data: saved);
      }
    }
    return resp;
  }

  static Future<ApiResponse> createContent(Map<String, dynamic> payload) {
    return _post('/content/create', body: payload);
  }

  /* Update a book's text fields (title, description, language, etc.).
     Only the keys you pass are sent. */
  static Future<ApiResponse> updateContent(
    String audiobookId,
    Map<String, dynamic> patch,
  ) async {
    await OfflineLibrary.forget(audiobookId);
    final resp = await _post('/content/$audiobookId/update', body: patch);
    if (resp.success && resp.data is Map<String, dynamic>) {
      return ApiResponse(
        success: true,
        message: resp.message,
        data: ContentItem.fromJson(resp.data as Map<String, dynamic>),
      );
    }
    return resp;
  }

  /* Delete a book. The database also removes its pages and history. */
  static Future<ApiResponse> deleteContent(String audiobookId) async {
    await OfflineLibrary.forget(audiobookId);
    return _post('/content/$audiobookId/delete');
  }

  /* Update one page. [imagePath] is optional - leave it out to keep the
     current image, or pass one to replace it. */
  static Future<ApiResponse> updateAudiobookPage({
    required String audiobookId,
    required String pageId,
    String? text,
    int? pageNumber,
    int? audioStartMs,
    String? imagePath,
  }) async {
    await OfflineLibrary.forget(audiobookId);
    if (!await _hasNetworkConnection()) {
      return ApiResponse.failure(
        'No internet connection. Please check your network settings.',
        error: 'NO_CONNECTIVITY',
      );
    }
    try {
      final token = await _currentToken();
      if (token == null || token.isEmpty) {
        return ApiResponse.failure('Not signed in', error: 'NO_SESSION');
      }

      final request = http.MultipartRequest(
        'POST',
        Uri.parse('$baseUrl/content/$audiobookId/pages/$pageId/update'),
      );
      request.headers['Authorization'] = 'Bearer $token';
      request.headers['Accept'] = 'application/json';
      if (text != null) request.fields['text'] = text;
      if (pageNumber != null) request.fields['page_number'] = '$pageNumber';
      if (audioStartMs != null) {
        request.fields['audio_start_ms'] = '$audioStartMs';
      }
      if (imagePath != null && imagePath.isNotEmpty) {
        request.files
            .add(await http.MultipartFile.fromPath('image', imagePath));
      }

      final streamed =
          await request.send().timeout(const Duration(seconds: 60));
      final response = await http.Response.fromStream(streamed);
      if (response.body.isEmpty) {
        return ApiResponse.failure('Empty response', error: 'EMPTY_BODY');
      }
      final decoded = jsonDecode(response.body);
      if (decoded is! Map<String, dynamic>) {
        return ApiResponse.failure('Unexpected response shape',
            error: 'BAD_SHAPE');
      }
      return ApiResponse.fromBackend(decoded);
    } on TimeoutException {
      return ApiResponse.failure('Upload timed out', error: 'TIMEOUT');
    } catch (e) {
      return ApiResponse.failure('Upload failed: $e', error: 'UNKNOWN');
    }
  }

  // Delete a single page from an audiobook.
  static Future<ApiResponse> deleteAudiobookPage({
    required String audiobookId,
    required String pageId,
  }) async {
    await OfflineLibrary.forget(audiobookId);
    return _post('/content/$audiobookId/pages/$pageId/delete');
  }

  /* Create a book with an optional cover image. Returns the new
     ContentItem (with its id) on success. */
  static Future<ApiResponse> createContentWithCover({
    required String title,
    String? topic,
    String? difficulty,
    String? tags,
    String? type,
    String? contentText,
    String? coverImagePath,
    String? audioFilePath, // optional whole-book narration recording
    String? language, // 'en' or 'ms'
    String? trackId,  // BGM track UUID, or null for none
    int bgmVolume = 30,
    String bookFormat = 'linear', // or 'interactive'
  }) async {
    if (!await _hasNetworkConnection()) {
      return ApiResponse.failure(
        'No internet connection. Please check your network settings.',
        error: 'NO_CONNECTIVITY',
      );
    }
    try {
      final token = await _currentToken();
      if (token == null || token.isEmpty) {
        return ApiResponse.failure('Not signed in', error: 'NO_SESSION');
      }

      final request = http.MultipartRequest(
        'POST',
        Uri.parse('$baseUrl/content/create'),
      );
      request.headers['Authorization'] = 'Bearer $token';
      request.headers['Accept'] = 'application/json';
      request.fields['title'] = title;
      request.fields['type'] = type ?? 'Text';
      request.fields['book_format'] = bookFormat;
      request.fields['is_user_uploaded'] = '1';
      if (topic != null && topic.isNotEmpty) request.fields['topic'] = topic;
      if (difficulty != null && difficulty.isNotEmpty) {
        request.fields['difficulty'] = difficulty;
      }
      if (tags != null && tags.isNotEmpty) request.fields['tags'] = tags;
      if (contentText != null && contentText.isNotEmpty) {
        request.fields['content_text'] = contentText;
      }
      if (coverImagePath != null && coverImagePath.isNotEmpty) {
        request.files
            .add(await http.MultipartFile.fromPath('cover_image', coverImagePath));
      }
      if (audioFilePath != null && audioFilePath.isNotEmpty) {
        request.files
            .add(await http.MultipartFile.fromPath('audio_file', audioFilePath));
      }
      if (language != null && language.isNotEmpty) {
        request.fields['language'] = language;
      }
      if (trackId != null && trackId.isNotEmpty) {
        request.fields['track_id'] = trackId;
      }
      request.fields['bgm_volume'] = bgmVolume.toString();

      final streamed = await request.send().timeout(const Duration(seconds: 60));
      final response = await http.Response.fromStream(streamed);
      if (response.body.isEmpty) {
        return ApiResponse.failure('Empty response', error: 'EMPTY_BODY');
      }
      final decoded = jsonDecode(response.body);
      if (decoded is! Map<String, dynamic>) {
        return ApiResponse.failure('Unexpected response shape', error: 'BAD_SHAPE');
      }
      final resp = ApiResponse.fromBackend(decoded);
      if (resp.success && resp.data is Map<String, dynamic>) {
        return ApiResponse(
          success: true,
          message: resp.message,
          data: ContentItem.fromJson(resp.data as Map<String, dynamic>),
        );
      }
      return resp;
    } on TimeoutException {
      return ApiResponse.failure('Upload timed out', error: 'TIMEOUT');
    } catch (e) {
      return ApiResponse.failure('Upload failed: $e', error: 'UNKNOWN');
    }
  }

  // Add one page (text + optional image file) to an audiobook via multipart.
  static Future<ApiResponse> addAudiobookPage({
    required String audiobookId,
    required int pageNumber,
    String? text,
    String? imagePath,
    /* Where this page starts in the recording, in ms. Null = not marked;
       page 1 is 0. */
    int? audioStartMs,
    /* Interactive books: answers on an interaction page, whether the next
       page splits, and (on a split page) which answer leads to it. */
    List<String>? choices,
    bool isSplit = false,
    int? branchIndex,
  }) async {
    await OfflineLibrary.forget(audiobookId);
    if (!await _hasNetworkConnection()) {
      return ApiResponse.failure(
        'No internet connection. Please check your network settings.',
        error: 'NO_CONNECTIVITY',
      );
    }
    try {
      final token = await _currentToken();
      if (token == null || token.isEmpty) {
        return ApiResponse.failure('Not signed in', error: 'NO_SESSION');
      }

      final request = http.MultipartRequest(
        'POST',
        Uri.parse('$baseUrl/content/$audiobookId/pages'),
      );
      request.headers['Authorization'] = 'Bearer $token';
      request.headers['Accept'] = 'application/json';
      request.fields['page_number'] = '$pageNumber';
      if (text != null && text.isNotEmpty) request.fields['text'] = text;
      if (imagePath != null && imagePath.isNotEmpty) {
        request.files.add(await http.MultipartFile.fromPath('image', imagePath));
      }
      if (audioStartMs != null && audioStartMs >= 0) {
        request.fields['audio_start_ms'] = '$audioStartMs';
      }
      if (choices != null && choices.isNotEmpty) {
        request.fields['choices'] = jsonEncode(choices);
        request.fields['is_split'] = isSplit ? '1' : '0';
      }
      if (branchIndex != null) request.fields['branch_index'] = '$branchIndex';

      final streamed = await request.send().timeout(const Duration(seconds: 60));
      final response = await http.Response.fromStream(streamed);

      if (response.body.isEmpty) {
        return ApiResponse.failure('Empty response', error: 'EMPTY_BODY');
      }
      final decoded = jsonDecode(response.body);
      if (decoded is! Map<String, dynamic>) {
        return ApiResponse.failure('Unexpected response shape', error: 'BAD_SHAPE');
      }
      return ApiResponse.fromBackend(decoded);
    } on TimeoutException {
      return ApiResponse.failure('Upload timed out', error: 'TIMEOUT');
    } catch (e) {
      return ApiResponse.failure('Upload failed: $e', error: 'UNKNOWN');
    }
  }

  /* Ask Gemini to make a story (and maybe a cover) and save it as a new
     book. Returns the new ContentItem on success. */
  static Future<ApiResponse> generateAiContent({
    required String topic,
    String? ageGroup,
    String? category,
    String? difficulty,
    String? tags,
    String? sourceText,
    bool generateImage = true,
    int? pageCount,
    String? language,     // 'en' or 'ms'
    String? trackId,      // null = auto-select; omit key entirely = no BGM
    bool includeBgm = false,
    int bgmVolume = 30,
    // Interactive books: how many question pages, and how many of them split.
    bool interactive = false,
    int interactionCount = 0,
    int splitCount = 0,
  }) async {
    final resp = await _post(
      '/content/generate',
      // Interactive stories may need a second AI pass to fix the layout.
      timeout: Duration(seconds: interactive ? 300 : 180),
      body: {
        if (interactive) ...{
          'book_format': 'interactive',
          'interaction_count': interactionCount,
          'split_count': splitCount,
        },
        'topic': topic,
        if (ageGroup != null && ageGroup.isNotEmpty) 'age_group': ageGroup,
        if (category != null && category.isNotEmpty) 'category': category,
        if (difficulty != null && difficulty.isNotEmpty) 'difficulty': difficulty,
        if (tags != null && tags.isNotEmpty) 'tags': tags,
        if (sourceText != null && sourceText.isNotEmpty) 'source_text': sourceText,
        'generate_image': generateImage,
        'page_count': ?pageCount,
        if (language != null && language.isNotEmpty) 'language': language,
        // BGM: only send track_id key when BGM is enabled (null = auto-select)
        if (includeBgm) 'track_id': trackId,
        if (includeBgm) 'bgm_volume': bgmVolume,
      },
    );
    if (resp.success && resp.data is Map<String, dynamic>) {
      return ApiResponse(
        success: true,
        message: resp.message,
        data: ContentItem.fromJson(resp.data as Map<String, dynamic>),
      );
    }
    return resp;
  }

  /* Get a Gemini voice clip for a page of text (reused if already made).
     Returns the audio URL in `data`. */
  static Future<ApiResponse> getNaturalVoiceUrl({
    required String text,
    String? voice,
  }) async {
    final resp = await _post(
      '/tts/speak',
      timeout: const Duration(seconds: 70),
      body: {
        'text': text,
        if (voice != null && voice.isNotEmpty) 'voice': voice,
      },
    );
    if (resp.success && resp.data is Map<String, dynamic>) {
      final url = (resp.data as Map<String, dynamic>)['audio_url'];
      if (url is String && url.isNotEmpty) {
        return ApiResponse(success: true, message: resp.message, data: url);
      }
      return ApiResponse.failure('No audio was returned', error: 'NO_AUDIO');
    }
    return resp;
  }

  // listening history

  /* Session saves still on their way to the server. The player sends them
     fire-and-forget, so leaving Child Mode waits on these before reloading
     the children's listening minutes. */
  static final Set<Future<ApiResponse>> _pendingSessionSaves = {};

  static Future<ApiResponse> recordListeningSession({
    required String childId,
    required String audiobookId,
    int? durationSeconds,
    int? lastPositionSeconds,
    String? mood,
    bool? completed,
    int? pauseCount,
    int? skipCount,
    int? pagesTotal,
    int? pagesReached,
    int? backCount,
    double? speedUsed,
    double? textScaleUsed,
    String? voiceUsed,
  }) {
    final save = _post('/listening-history/record', body: {
      'child_id': childId,
      'audiobook_id': audiobookId,
      'duration_seconds': ?durationSeconds,
      'last_position_seconds': ?lastPositionSeconds,
      'mood': ?mood,
      'completed': ?completed,
      'pause_count': ?pauseCount,
      'skip_count': ?skipCount,
      // For the settings advisor (backend SettingsAdvisor).
      'pages_total': ?pagesTotal,
      'pages_reached': ?pagesReached,
      'back_count': ?backCount,
      'speed_used': ?speedUsed,
      'text_scale_used': ?textScaleUsed,
      'voice_used': ?voiceUsed,
    });
    _pendingSessionSaves.add(save);
    save.whenComplete(() => _pendingSessionSaves.remove(save));
    return save;
  }

  // Completes once every session save sent so far has finished.
  static Future<void> pendingSessionSaves() =>
      Future.wait(_pendingSessionSaves.toList()).then((_) {});

  /* Save [childId]'s YouTube genre counts to the account (table
     music_taste_counts). Days from [from] on are replaced as a whole. */
  static Future<ApiResponse> uploadMusicTaste(
    String childId, {
    required String from,
    required List<Map<String, dynamic>> counts,
  }) {
    return _post('/insights/$childId/music-taste', body: {'from': from, 'counts': counts});
  }

  static Future<ApiResponse> listeningHistoryFor(String childId) {
    return _post('/listening-history/child/$childId');
  }

  // insights

  static Future<ApiResponse> getInsightsOverview({String? childId}) async {
    final resp = await _post('/insights/overview', body: {
      if (childId != null && childId.isNotEmpty) 'child_id': childId,
    });
    if (resp.success && resp.data is Map<String, dynamic>) {
      return ApiResponse(
        success: true,
        message: resp.message,
        data: InsightsOverview.fromJson(resp.data as Map<String, dynamic>),
      );
    }
    return resp;
  }

  // UC-9: AI listening-behaviour suggestions

  /* Audiobooks picked for [childId] by the server's recommender. [mood] is
     today's mood if known; [taste] is how well each background-music genre
     suits the person's own music (only when they allowed YouTube access).
     On success `data` is a List<BookRecommendation>, best first. */
  static Future<ApiResponse> getRecommendations(
    String childId, {
    String? mood,
    Map<String, double>? taste,
    int limit = 3,
  }) async {
    final resp = await _post('/insights/$childId/recommendations', body: {
      'mood': ?mood,
      if (taste != null && taste.isNotEmpty) 'taste': taste,
      'limit': limit,
    });
    if (!resp.success || resp.data is! Map) return resp;
    final raw = (resp.data as Map)['items'];
    return ApiResponse(
      success: true,
      message: resp.message,
      data: [
        if (raw is List)
          for (final r in raw)
            if (r is Map<String, dynamic>) BookRecommendation.fromJson(r),
      ],
    );
  }

  /* Get the saved tips for [childId] without calling Gemini. Used when the
     insights page first opens. */
  static Future<ApiResponse> getSuggestions(String childId) async {
    final resp = await _post('/insights/$childId/suggestions');
    return _wrapSuggestionResponse(resp);
  }

  /* Run a fresh analysis for [childId]. Takes a few seconds; if it fails the
     backend returns the old tips marked `isStale`. */
  static Future<ApiResponse> analyseListening(String childId) async {
    final resp = await _post('/insights/$childId/analyse');
    return _wrapSuggestionResponse(resp);
  }

  /* Accept one tip, optionally with an edited value. The backend writes it
     to the child's settings and marks the tip accepted. */
  static Future<ApiResponse> applySuggestion({
    required String childId,
    required String itemId,
    dynamic overrideValue,
  }) async {
    final resp = await _post('/insights/$childId/suggestions/apply', body: {
      'item_id': itemId,
      'override_value': ?overrideValue,
    });
    return _wrapSuggestionResponse(resp);
  }

  // Mark a suggestion as dismissed without touching child_settings.
  static Future<ApiResponse> dismissSuggestion({
    required String childId,
    required String itemId,
  }) async {
    final resp = await _post('/insights/$childId/suggestions/dismiss', body: {
      'item_id': itemId,
    });
    return _wrapSuggestionResponse(resp);
  }

  static ApiResponse _wrapSuggestionResponse(ApiResponse resp) {
    if (resp.success && resp.data is Map<String, dynamic>) {
      return ApiResponse(
        success: true,
        message: resp.message,
        data: AiSuggestion.fromJson(resp.data as Map<String, dynamic>),
      );
    }
    return resp;
  }

  // music tracks

  /* List music tracks. [tags] keeps only tracks with all the given tags;
     [search] matches the title or composer. */
  static Future<ApiResponse> listMusicTracks({
    List<String>? tags,
    String? search,
  }) async {
    final resp = await _post('/music-tracks/list', body: {
      if (tags != null && tags.isNotEmpty) 'tags': tags,
      if (search != null && search.isNotEmpty) 'search': search,
    });
    if (resp.success && resp.data is Map<String, dynamic>) {
      final raw = (resp.data as Map<String, dynamic>)['tracks'];
      final list = raw is List
          ? raw.whereType<Map<String, dynamic>>().map(MusicTrack.fromJson).toList()
          : <MusicTrack>[];
      return ApiResponse(success: true, message: resp.message, data: list);
    }
    return resp;
  }

  /* All the filter tags across active tracks: genres first, then emotion
     tags A-Z. `data` is ({List<String> tags, Set<String> genres}), where
     [genres] says which of the tags are genres. */
  static Future<ApiResponse> getMusicTrackTags() async {
    final resp = await _post('/music-tracks/tags');
    if (resp.success && resp.data is Map<String, dynamic>) {
      final map = resp.data as Map<String, dynamic>;
      List<String> words(Object? raw) =>
          raw is List ? raw.map((t) => t.toString()).toList() : <String>[];
      return ApiResponse(
        success: true,
        message: resp.message,
        data: (tags: words(map['tags']), genres: words(map['genres']).toSet()),
      );
    }
    return resp;
  }

  /* Upload the caregiver's own music. The server keeps mp3 as-is, converts
     other formats (mp4, m4a, wav...) to mp3 when it can, and has the AI tag
     it. On success `data` is the new [MusicTrack]. If the server can't
     convert the file, the failure message asks for an MP3 instead.
     [durationSecs] is a fallback for servers that can't measure it. */
  static Future<ApiResponse> uploadMusicTrack({
    required String filePath,
    String? title,
    String? composer,
    int? durationSecs,
  }) async {
    if (!await _hasNetworkConnection()) {
      return ApiResponse.failure(
        'No internet connection. Please check your network settings.',
        error: 'NO_CONNECTIVITY',
      );
    }
    try {
      final token = await _currentToken();
      if (token == null || token.isEmpty) {
        return ApiResponse.failure('Not signed in', error: 'NO_SESSION');
      }

      final request = http.MultipartRequest(
        'POST',
        Uri.parse('$baseUrl/music-tracks/upload'),
      );
      request.headers['Authorization'] = 'Bearer $token';
      request.headers['Accept'] = 'application/json';
      if (title != null && title.isNotEmpty) request.fields['title'] = title;
      if (composer != null && composer.isNotEmpty) {
        request.fields['composer'] = composer;
      }
      if (durationSecs != null && durationSecs > 0) {
        request.fields['duration_secs'] = '$durationSecs';
      }
      request.files
          .add(await http.MultipartFile.fromPath('music_file', filePath));

      // Upload + conversion + AI listening can take a while.
      final streamed = await request.send().timeout(const Duration(minutes: 4));
      final response = await http.Response.fromStream(streamed);
      if (response.statusCode == 413) {
        return ApiResponse.failure('This file is too large to upload.',
            error: 'TOO_LARGE');
      }
      if (response.body.isEmpty) {
        return ApiResponse.failure('Empty response', error: 'EMPTY_BODY');
      }
      final decoded = jsonDecode(response.body);
      if (decoded is! Map<String, dynamic>) {
        return ApiResponse.failure('Unexpected response shape', error: 'BAD_SHAPE');
      }
      final resp = ApiResponse.fromBackend(decoded);
      if (resp.success && resp.data is Map<String, dynamic>) {
        final raw = (resp.data as Map<String, dynamic>)['track'];
        if (raw is Map<String, dynamic>) {
          return ApiResponse(
            success: true,
            message: resp.message,
            data: MusicTrack.fromJson(raw),
          );
        }
      }
      return resp;
    } on TimeoutException {
      return ApiResponse.failure('Upload timed out', error: 'TIMEOUT');
    } catch (e) {
      return ApiResponse.failure('Upload failed: $e', error: 'UNKNOWN');
    }
  }

  // Given already-selected tags, return only tags that still produce results.
  static Future<ApiResponse> getCompatibleMusicTags(List<String> selected) async {
    final resp = await _post('/music-tracks/compatible-tags', body: {
      'selected_tags': selected,
    });
    if (resp.success && resp.data is Map<String, dynamic>) {
      final raw = (resp.data as Map<String, dynamic>)['tags'];
      final list = raw is List ? raw.map((t) => t.toString()).toList() : <String>[];
      return ApiResponse(success: true, message: resp.message, data: list);
    }
    return resp;
  }

  // community: membership + invites

  // Is the current caregiver a community member yet? (data has is_member)
  static Future<ApiResponse> communityStatus() => _post('/community/status');

  // Opt in to the community.
  static Future<ApiResponse> joinCommunity() => _post('/community/join');

  // Make an invite code to share with another family.
  static Future<ApiResponse> createInvite({String? email}) async {
    final resp = await _post('/community/invites/create', body: {
      'email': ?email,
    });
    if (resp.success && resp.data is Map<String, dynamic>) {
      return ApiResponse(
        success: true,
        message: resp.message,
        data: CommunityInvite.fromJson(resp.data as Map<String, dynamic>),
      );
    }
    return resp;
  }

  // Invite codes I created.
  static Future<ApiResponse> myInvites() async {
    final resp = await _post('/community/invites');
    return _wrapList(resp, CommunityInvite.fromJson);
  }

  // Redeem an invite code to join.
  static Future<ApiResponse> acceptInvite(String code) =>
      _post('/community/invites/accept', body: {'code': code});

  // community: friends + profiles

  // Search members by name or email.
  static Future<ApiResponse> searchMembers(String term) async {
    final resp = await _post('/friends/search', body: {'search': term});
    return _wrapList(resp, Member.fromJson);
  }

  // My accepted friends.
  static Future<ApiResponse> listFriends() async {
    final resp = await _post('/friends');
    return _wrapList(resp, Member.fromJson);
  }

  // Friend requests other people sent me (as Members tagged request_received).
  static Future<ApiResponse> pendingRequests() async {
    final resp = await _post('/friends/pending');
    if (resp.success && resp.data is List) {
      final list = (resp.data as List).whereType<Map<String, dynamic>>().map((row) {
        final person = Map<String, dynamic>.from(row['person'] as Map? ?? {});
        person['friendship_id'] = row['friendship_id'];
        person['relation'] = 'request_received';
        return Member.fromJson(person);
      }).toList();
      return ApiResponse(success: true, message: resp.message, data: list);
    }
    return resp;
  }

  static Future<ApiResponse> sendFriendRequest(String caregiverId) =>
      _post('/friends/request', body: {'caregiver_id': caregiverId});

  static Future<ApiResponse> respondFriendRequest(String friendshipId, bool accept) =>
      _post('/friends/respond', body: {
        'friendship_id': friendshipId,
        'action': accept ? 'accept' : 'decline',
      });

  static Future<ApiResponse> removeFriend(String caregiverId) =>
      _post('/friends/remove', body: {'caregiver_id': caregiverId});

  // Answers to friend requests I sent that I haven't seen yet.
  static Future<ApiResponse> friendRequestUpdates() async {
    final resp = await _post('/friends/updates');
    return _wrapList(resp, FriendUpdate.fromJson);
  }

  static Future<ApiResponse> markFriendUpdatesSeen() =>
      _post('/friends/updates/seen');

  // A member's profile plus how many books they've shared.
  static Future<ApiResponse> memberProfile(String caregiverId) async {
    final resp = await _post('/friends/profile', body: {'caregiver_id': caregiverId});
    if (resp.success && resp.data is Map<String, dynamic>) {
      return ApiResponse(
        success: true,
        message: resp.message,
        data: Member.fromJson(resp.data as Map<String, dynamic>),
      );
    }
    return resp;
  }

  // community: chat

  static Future<ApiResponse> listConversations() async {
    final resp = await _post('/chat');
    return _wrapList(resp, Conversation.fromJson);
  }

  // Start or reuse a one-to-one chat.
  static Future<ApiResponse> startDirectChat(String caregiverId) async {
    final resp = await _post('/chat/direct', body: {'caregiver_id': caregiverId});
    return _wrapOne(resp, Conversation.fromJson);
  }

  static Future<ApiResponse> createGroupChat(String title, List<String> participantIds) async {
    final resp = await _post('/chat/group', body: {
      'title': title,
      'participant_ids': participantIds,
    });
    return _wrapOne(resp, Conversation.fromJson);
  }

  static Future<ApiResponse> conversationMessages(String conversationId) async {
    final resp = await _post('/chat/$conversationId/messages');
    return _wrapList(resp, ChatMessage.fromJson);
  }

  /* Send text, an audiobook, or both. The book must be one I can open
     (my own, or one shared with me). */
  static Future<ApiResponse> sendChatMessage(
    String conversationId,
    String body, {
    String? audiobookId,
  }) async {
    final resp = await _post('/chat/$conversationId/send', body: {
      if (body.isNotEmpty) 'body': body,
      'audiobook_id': ?audiobookId,
    });
    return _wrapOne(resp, ChatMessage.fromJson);
  }

  /* Save a book shared in a chat or hub post into my own library. Returns
     the copy (or the one saved before) as a ContentItem. */
  static Future<ApiResponse> saveAudiobookCopy(String audiobookId) async {
    final resp = await _post('/content/$audiobookId/save-copy');
    if (resp.success && resp.data is Map<String, dynamic>) {
      return ApiResponse(
        success: true,
        message: resp.message,
        data: ContentItem.fromJson(resp.data as Map<String, dynamic>),
      );
    }
    return resp;
  }

  // contacts: my favorite / block / mute / chat background for a member

  static Future<ApiResponse> contactSettings(String contactId) async {
    final resp = await _post('/contacts/$contactId');
    return _wrapContactSettings(resp);
  }

  /* Change any of is_favorite / is_blocked / is_muted, or the background
     (background_type none|color|gradient + background_value). */
  static Future<ApiResponse> updateContactSettings(
    String contactId,
    Map<String, dynamic> patch,
  ) async {
    final resp = await _post('/contacts/$contactId/update', body: patch);
    return _wrapContactSettings(resp);
  }

  // Upload a picture as this contact's chat background.
  static Future<ApiResponse> uploadChatBackground(
    String contactId,
    String imagePath,
  ) async {
    if (!await _hasNetworkConnection()) {
      return ApiResponse.failure(
        'No internet connection. Please check your network settings.',
        error: 'NO_CONNECTIVITY',
      );
    }
    try {
      final token = await _currentToken();
      if (token == null || token.isEmpty) {
        return ApiResponse.failure('Not signed in', error: 'NO_SESSION');
      }
      final request = http.MultipartRequest(
        'POST',
        Uri.parse('$baseUrl/contacts/$contactId/background'),
      );
      request.headers['Authorization'] = 'Bearer $token';
      request.headers['Accept'] = 'application/json';
      request.files.add(await http.MultipartFile.fromPath('image', imagePath));

      final streamed = await request.send().timeout(const Duration(seconds: 60));
      final response = await http.Response.fromStream(streamed);
      final decoded = response.body.isEmpty ? null : jsonDecode(response.body);
      if (decoded is! Map<String, dynamic>) {
        return ApiResponse.failure('Unexpected response shape', error: 'BAD_SHAPE');
      }
      return _wrapContactSettings(ApiResponse.fromBackend(decoded));
    } on TimeoutException {
      return ApiResponse.failure('Upload timed out', error: 'TIMEOUT');
    } catch (e) {
      return ApiResponse.failure('Upload failed: $e', error: 'UNKNOWN');
    }
  }

  static Future<ApiResponse> favoriteContacts() async =>
      _wrapList(await _post('/contacts/favorites'), ContactEntry.fromJson);

  static Future<ApiResponse> blockedContacts() async =>
      _wrapList(await _post('/contacts/blocked'), ContactEntry.fromJson);

  static ApiResponse _wrapContactSettings(ApiResponse resp) {
    final settings = resp.success ? ContactSettings.fromJson(resp.data) : null;
    return settings == null
        ? resp
        : ApiResponse(success: true, message: resp.message, data: settings);
  }

  static Future<ApiResponse> markConversationRead(String conversationId) =>
      _post('/chat/$conversationId/read');

  // community: hub

  static Future<ApiResponse> hubFeed() async {
    final resp = await _post('/hub/feed');
    return _wrapList(resp, HubPost.fromJson);
  }

  static Future<ApiResponse> sharePost({
    String? audiobookId,
    String? caption,
    bool includeMusic = false,
  }) async {
    final resp = await _post('/hub/create', body: {
      'audiobook_id': ?audiobookId,
      'caption': ?caption,
      'include_music': includeMusic,
    });
    return _wrapOne(resp, HubPost.fromJson);
  }

  static Future<ApiResponse> deleteHubPost(String postId) =>
      _post('/hub/$postId/delete');

  static Future<ApiResponse> likePost(String postId) =>
      _post('/hub/$postId/like');

  /* Leave my emoji reaction on a post (one per person; another emoji
     replaces it). Separate from likes. The reply has the new totals. */
  static Future<ApiResponse> reactToPost(String postId, String emoji) =>
      _post('/hub/$postId/react', body: {'emoji': emoji});

  static Future<ApiResponse> removePostReaction(String postId) =>
      _post('/hub/$postId/unreact');

  static Future<ApiResponse> unlikePost(String postId) =>
      _post('/hub/$postId/unlike');

  static Future<ApiResponse> postComments(String postId) async {
    final resp = await _post('/hub/$postId/comments');
    return _wrapList(resp, HubComment.fromJson);
  }

  static Future<ApiResponse> addPostComment(String postId, String body) async {
    final resp = await _post('/hub/$postId/comments/add', body: {'body': body});
    return _wrapOne(resp, HubComment.fromJson);
  }

  static Future<ApiResponse> deletePostComment(String postId, String commentId) =>
      _post('/hub/$postId/comments/$commentId/delete');

  // Parse a list-returning response into typed models.
  static ApiResponse _wrapList<T>(ApiResponse resp, T Function(Map<String, dynamic>) build) {
    if (resp.success && resp.data is List) {
      final list = (resp.data as List)
          .whereType<Map<String, dynamic>>()
          .map(build)
          .toList();
      return ApiResponse(success: true, message: resp.message, data: list);
    }
    return resp;
  }

  // Parse a single-object response into a typed model.
  static ApiResponse _wrapOne<T>(ApiResponse resp, T Function(Map<String, dynamic>) build) {
    if (resp.success && resp.data is Map<String, dynamic>) {
      return ApiResponse(
        success: true,
        message: resp.message,
        data: build(resp.data as Map<String, dynamic>),
      );
    }
    return resp;
  }
}
