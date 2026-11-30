<?php
/**
 * 內容欄位：以 WordPress 內建 post meta 註冊（取代 ACF，ADR-017）。
 *
 * 欄位與 meta key 與原 ACF 版完全相同，既有資料不需轉換；不設 default，未填欄位讀回仍是空字串，
 * 內容指紋（Content_Model::fingerprint）與舊資料一致，不會因改版而全面遞增版本。
 *   影片    sc_youtube_url（YouTube 網址，發布前必填）、sc_duration_seconds（片長秒數，0＝未填）
 *   Podcast sc_audio_attachment（媒體庫音訊附件 ID，0＝未選）、sc_audio_url（核准 HTTPS 音訊網址）、sc_duration_seconds
 *   共用    sc_is_sample（示例內容）、sc_exclude（不在主站公開）
 *
 * 安全設計：
 *   - 只有能編輯該篇內容的使用者能寫入（auth_callback → edit_post）。
 *   - REST 只在 edit 情境回傳這些欄位（區塊編輯器用），公開的 /wp/v2 讀取看不到。
 *   - 標為受保護 meta：不出現在「自訂欄位」面板，避免繞過下方驗證。
 *   - 經 REST 寫入（含區塊編輯器與自動儲存）時由 validate() 檢查，不合格回 400 與中文說明。
 *   - revisions_enabled：修訂與自動儲存帶著欄位值，預覽快照的正文與欄位屬同一版本（API-12）。
 *
 * 編輯畫面：assets/editor-fields.js 在區塊編輯器右側「文件」設定加上欄位面板（不需建置步驟）。
 *
 * @package SiteContent
 */

namespace SiteContent;

defined( 'ABSPATH' ) || exit;

final class Fields {

	public const SCRIPT_HANDLE = 'site-content-editor-fields';

	private const URL_MAX = 2048;

	private const DURATION_MAX = 86400;

	public static function init(): void {
		add_action( 'init', array( self::class, 'register' ), 20 );
		add_filter( 'is_protected_meta', array( self::class, 'protect' ), 10, 3 );
		foreach ( Support::post_types() as $post_type ) {
			add_filter( 'rest_pre_insert_' . $post_type, array( self::class, 'validate' ), 10, 2 );
		}
		add_action( 'enqueue_block_editor_assets', array( self::class, 'enqueue_editor' ) );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'validate_autosave' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'autosave_draft_meta' ), 10, 3 );
	}

	/**
	 * 欄位定義：meta key → 型別、適用內容型別、說明。
	 *
	 * @return array<string,array{type:string,post_types:string[],label:string}>
	 */
	public static function definitions(): array {
		$all = Support::post_types();
		return array(
			'sc_is_sample'        => array(
				'type'       => 'boolean',
				'post_types' => $all,
				'label'      => '示例內容',
			),
			'sc_exclude'          => array(
				'type'       => 'boolean',
				'post_types' => $all,
				'label'      => '不在主站公開',
			),
			'sc_youtube_url'      => array(
				'type'       => 'string',
				'post_types' => array( 'sc_video' ),
				'label'      => 'YouTube 網址',
			),
			'sc_duration_seconds' => array(
				'type'       => 'integer',
				'post_types' => array( 'sc_video', 'sc_podcast' ),
				'label'      => '長度（秒）',
			),
			'sc_audio_attachment' => array(
				'type'       => 'integer',
				'post_types' => array( 'sc_podcast' ),
				'label'      => '音訊檔（媒體庫）',
			),
			'sc_audio_url'        => array(
				'type'       => 'string',
				'post_types' => array( 'sc_podcast' ),
				'label'      => '音訊網址（核准來源）',
			),
		);
	}

	public static function register(): void {
		foreach ( self::definitions() as $key => $def ) {
			foreach ( $def['post_types'] as $post_type ) {
				register_post_meta(
					$post_type,
					$key,
					array(
						'type'              => $def['type'],
						'description'       => $def['label'],
						'single'            => true,
						'sanitize_callback' => array( self::class, 'sanitize_' . $def['type'] ),
						'auth_callback'     => array( self::class, 'can_edit' ),
						'revisions_enabled' => post_type_supports( $post_type, 'revisions' ),
						'show_in_rest'      => array(
							'schema' => array(
								'type'    => $def['type'],
								'context' => array( 'edit' ),
							),
						),
					)
				);
			}
		}
	}

	/**
	 * @param mixed $allowed  先前結果（未使用）。
	 * @param mixed $meta_key meta key。
	 * @param mixed $post_id  內容 ID。
	 */
	public static function can_edit( $allowed, $meta_key = '', $post_id = 0 ): bool {
		return (int) $post_id > 0 && current_user_can( 'edit_post', (int) $post_id );
	}

	/**
	 * @param mixed $protected 原判定。
	 * @param mixed $meta_key  meta key。
	 * @param mixed $meta_type meta 類型。
	 */
	public static function protect( $protected, $meta_key = '', $meta_type = '' ): bool {
		if ( 'post' === $meta_type && is_string( $meta_key ) && array_key_exists( $meta_key, self::definitions() ) ) {
			return true;
		}
		return (bool) $protected;
	}

	/**
	 * 布林以 '1'／'' 儲存，與既有資料及 Content_Model 的 '1' === 判定一致。
	 *
	 * @param mixed $value 輸入值。
	 */
	public static function sanitize_boolean( $value ): string {
		return rest_sanitize_boolean( $value ) ? '1' : '';
	}

	/**
	 * @param mixed $value 輸入值。
	 */
	public static function sanitize_integer( $value ): int {
		if ( is_int( $value ) ) {
			return max( 0, $value );
		}
		if ( is_string( $value ) && preg_match( '/^\s*[0-9]{1,10}\s*$/', $value ) ) {
			return (int) trim( $value );
		}
		return 0;
	}

	/**
	 * 網址欄位：去頭尾空白與控制字元、限制長度；格式由 validate() 與 Content_Model 把關。
	 *
	 * @param mixed $value 輸入值。
	 */
	public static function sanitize_string( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', wp_check_invalid_utf8( $value ) ) );
		return strlen( $value ) > self::URL_MAX ? '' : $value;
	}

	/**
	 * REST 寫入前檢查（區塊編輯器儲存、自動儲存、API 用戶端都經過這裡）。
	 *
	 * @param mixed            $prepared_post 準備寫入的內容（stdClass）或先前的錯誤。
	 * @param \WP_REST_Request $request       請求。
	 * @return mixed
	 */
	public static function validate( $prepared_post, $request ) {
		if ( is_wp_error( $prepared_post ) || ! is_object( $prepared_post ) || ! $request instanceof \WP_REST_Request ) {
			return $prepared_post;
		}
		$post_id   = isset( $prepared_post->ID ) ? (int) $prepared_post->ID : 0;
		$existing  = $post_id > 0 ? get_post( $post_id ) : null;
		$post_type = isset( $prepared_post->post_type ) ? (string) $prepared_post->post_type : ( $existing instanceof \WP_Post ? $existing->post_type : '' );
		$meta      = $request->get_param( 'meta' );
		$meta      = is_array( $meta ) ? $meta : array();
		$value     = static function ( string $key ) use ( $meta, $existing ) {
			if ( array_key_exists( $key, $meta ) ) {
				return $meta[ $key ];
			}
			return $existing instanceof \WP_Post ? get_post_meta( $existing->ID, $key, true ) : '';
		};

		if ( array_key_exists( 'sc_duration_seconds', $meta ) && null !== $meta['sc_duration_seconds'] ) {
			$duration = $meta['sc_duration_seconds'];
			if ( ! ( is_int( $duration ) || ( is_string( $duration ) && preg_match( '/^[0-9]{1,6}$/', $duration ) ) ) || (int) $duration < 0 || (int) $duration > self::DURATION_MAX ) {
				return self::error( 'sc_duration_seconds', '長度請填 1 到 86400 之間的整數秒數（不填請留空）。' );
			}
		}

		if ( 'sc_video' === $post_type ) {
			$url = $value( 'sc_youtube_url' );
			$url = is_string( $url ) ? trim( $url ) : '';
			if ( '' !== $url && null === Content_Model::youtube_id( $url ) ) {
				return self::error( 'sc_youtube_url', '請輸入有效的 YouTube 影片網址（youtube.com/watch?v=… 或 youtu.be/…，影片 ID 為 11 碼）。' );
			}
			$status = isset( $prepared_post->post_status ) ? (string) $prepared_post->post_status : ( $existing instanceof \WP_Post ? $existing->post_status : 'draft' );
			if ( '' === $url && in_array( $status, array( 'publish', 'future' ), true ) ) {
				return self::error( 'sc_youtube_url', '發布影片前，請先在右側「影片設定」填寫 YouTube 網址。' );
			}
		}

		if ( 'sc_podcast' === $post_type ) {
			if ( array_key_exists( 'sc_audio_url', $meta ) ) {
				$url = is_string( $meta['sc_audio_url'] ) ? trim( $meta['sc_audio_url'] ) : '';
				$ext = strtolower( (string) pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
				if ( '' !== $url && ( ! Content_Model::is_allowed_audio_url( $url ) || ! isset( Content_Model::AUDIO_MIME_BY_EXT[ $ext ] ) ) ) {
					return self::error( 'sc_audio_url', '音訊網址必須是核准主機的 https 網址，副檔名為 mp3、m4a、wav 或 ogg；建議直接上傳到媒體庫。' );
				}
			}
			if ( array_key_exists( 'sc_audio_attachment', $meta ) && null !== $meta['sc_audio_attachment'] ) {
				$id = is_numeric( $meta['sc_audio_attachment'] ) ? (int) $meta['sc_audio_attachment'] : -1;
				if ( $id < 0 || ( $id > 0 && ! self::is_audio_attachment( $id ) ) ) {
					return self::error( 'sc_audio_attachment', '請從媒體庫選擇 mp3、m4a、wav 或 ogg 音訊檔。' );
				}
			}
		}

		return $prepared_post;
	}

	/**
	 * 自動儲存路由（/wp/v2/<型別>/<ID>/autosaves）不理會 rest_pre_insert 回傳的錯誤（核心直接在錯誤物件上
	 * 繼續處理），所以在進入處理程式前另外檢查一次，規則與 validate() 相同。
	 *
	 * @param mixed            $response 先前結果（null 表示繼續）。
	 * @param mixed            $handler  路由設定（未使用）。
	 * @param \WP_REST_Request $request  請求。
	 * @return mixed
	 */
	public static function validate_autosave( $response, $handler, $request ) {
		if ( null !== $response || ! $request instanceof \WP_REST_Request || 'POST' !== $request->get_method() ) {
			return $response;
		}
		$post = self::autosave_parent( $request );
		if ( null === $post ) {
			return $response;
		}
		$prepared              = new \stdClass();
		$prepared->ID          = (int) $post->ID;
		$prepared->post_type   = $post->post_type;
		$prepared->post_status = 'auto-draft' === $post->post_status ? 'draft' : $post->post_status;
		$result                = self::validate( $prepared, $request );
		return is_wp_error( $result ) ? $result : $response;
	}

	/**
	 * 自動儲存請求對應的內容（只限本外掛管理的四種型別）。
	 */
	private static function autosave_parent( \WP_REST_Request $request ): ?\WP_Post {
		if ( ! preg_match( '#^/wp/v2/([a-z0-9_-]+)/([0-9]+)/autosaves$#', (string) $request->get_route(), $m ) ) {
			return null;
		}
		$post = get_post( (int) $m[2] );
		return ( $post instanceof \WP_Post && in_array( $post->post_type, Support::post_types(), true ) ) ? $post : null;
	}

	/**
	 * 作者自己的草稿按「預覽」時，WordPress 的自動儲存直接更新草稿本身，但會略過請求裡的欄位值
	 * （只有建立自動儲存修訂時才寫 meta）。這裡補寫，讓預覽看到剛改的影片網址或音訊；
	 * 欄位值已在 validate() 檢查過，寫入仍經 REST meta 的權限與清理（與一般儲存相同）。
	 *
	 * @param mixed            $response 回應或錯誤。
	 * @param mixed            $handler  路由設定（未使用）。
	 * @param \WP_REST_Request $request  請求。
	 * @return mixed
	 */
	public static function autosave_draft_meta( $response, $handler, $request ) {
		if ( ! $request instanceof \WP_REST_Request || 'POST' !== $request->get_method() || is_wp_error( $response ) ) {
			return $response;
		}
		$post = self::autosave_parent( $request );
		$meta = $request->get_param( 'meta' );
		if ( null === $post || ! is_array( $meta ) || array() === $meta ) {
			return $response;
		}
		$post = get_post( $post->ID ); // 處理程式可能已更新草稿，重新讀取狀態。
		if ( ! $post instanceof \WP_Post ) {
			return $response;
		}
		$data = $response instanceof \WP_REST_Response ? $response->get_data() : ( is_array( $response ) ? $response : array() );
		// 只處理「自動儲存＝直接更新草稿」的情況（回應的 ID 就是草稿本身）；另建自動儲存修訂時核心已寫入 meta。
		if ( (int) ( $data['id'] ?? 0 ) !== (int) $post->ID || ! in_array( $post->post_status, array( 'draft', 'auto-draft' ), true ) ) {
			return $response;
		}
		$result = ( new \WP_REST_Post_Meta_Fields( $post->post_type ) )->update_value( $meta, (int) $post->ID );
		if ( is_wp_error( $result ) ) {
			Support::log( 'warning', 'autosave_meta_failed', array( 'content_id' => (int) $post->ID, 'error' => $result->get_error_message() ) );
		}
		return $response;
	}

	public static function is_audio_attachment( int $attachment_id ): bool {
		$attachment = get_post( $attachment_id );
		if ( ! $attachment instanceof \WP_Post || 'attachment' !== $attachment->post_type || ! wp_attachment_is( 'audio', $attachment ) ) {
			return false;
		}
		$url = (string) wp_get_attachment_url( $attachment_id );
		$ext = strtolower( (string) pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
		return isset( Content_Model::AUDIO_MIME_BY_EXT[ $ext ] ) && Content_Model::is_allowed_audio_url( $url );
	}

	private static function error( string $field, string $message ): \WP_Error {
		return new \WP_Error(
			'site_content_invalid_field',
			$message,
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}

	/**
	 * 區塊編輯器的欄位面板：只在本外掛管理的四種內容型別載入。
	 */
	public static function enqueue_editor(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( (string) $screen->post_type, Support::post_types(), true ) ) {
			return;
		}
		$file = SITE_CONTENT_DIR . '/assets/editor-fields.js';
		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			plugins_url( 'assets/editor-fields.js', SITE_CONTENT_FILE ),
			array( 'wp-plugins', 'wp-editor', 'wp-edit-post', 'wp-element', 'wp-components', 'wp-data', 'wp-core-data', 'wp-block-editor' ),
			SITE_CONTENT_VERSION . '-' . substr( (string) md5_file( $file ), 0, 8 ),
			true
		);
	}
}
