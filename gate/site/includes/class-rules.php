<?php
/**
 * Criteria, weights, statuses, critical codes and AI rubric.
 *
 * @package NguyenTu\SeoQaGate
 */

namespace NguyenTu\SeoQaGate;

defined( 'ABSPATH' ) || exit;

/**
 * Static rule book shared by Engine, REST, abilities and UI.
 */
final class Rules {

	const STATUS_EXCELLENT          = 'EXCELLENT';
	const STATUS_PASS               = 'PASS';
	const STATUS_NEEDS_OPTIMIZATION = 'NEEDS_OPTIMIZATION';
	const STATUS_NEEDS_REVISION     = 'NEEDS_REVISION';
	const STATUS_FAIL               = 'FAIL';
	const STATUS_PENDING_REVIEW     = 'PENDING_REVIEW';
	const STATUS_HOLD               = 'HOLD';

	/**
	 * Criteria in fixed order: key => [label, max, php_max, ai_max].
	 *
	 * @return array
	 */
	public static function criteria(): array {
		return array(
			'title'           => array(
				'label'   => __( 'SEO Title', 'nguyentu-seo-qa-gate' ),
				'max'     => 10,
				'php_max' => 6,
				'ai_max'  => 4,
			),
			'meta'            => array(
				'label'   => __( 'Meta Description', 'nguyentu-seo-qa-gate' ),
				'max'     => 10,
				'php_max' => 6,
				'ai_max'  => 4,
			),
			'search_intent'   => array(
				'label'   => __( 'Search Intent', 'nguyentu-seo-qa-gate' ),
				'max'     => 10,
				'php_max' => 0,
				'ai_max'  => 10,
			),
			'content_quality' => array(
				'label'   => __( 'Chất lượng & hữu ích', 'nguyentu-seo-qa-gate' ),
				'max'     => 15,
				'php_max' => 5,
				'ai_max'  => 10,
			),
			'uniqueness'      => array(
				'label'   => __( 'Độc đáo & chống trùng lặp', 'nguyentu-seo-qa-gate' ),
				'max'     => 10,
				'php_max' => 6,
				'ai_max'  => 4,
			),
			'structure'       => array(
				'label'   => __( 'H1/H2/H3 & cấu trúc', 'nguyentu-seo-qa-gate' ),
				'max'     => 5,
				'php_max' => 5,
				'ai_max'  => 0,
			),
			'semantic'        => array(
				'label'   => __( 'Semantic SEO', 'nguyentu-seo-qa-gate' ),
				'max'     => 5,
				'php_max' => 0,
				'ai_max'  => 5,
			),
			'internal_links'  => array(
				'label'   => __( 'Internal Link, Hub, Silo', 'nguyentu-seo-qa-gate' ),
				'max'     => 10,
				'php_max' => 7,
				'ai_max'  => 3,
			),
			'eeat'            => array(
				'label'   => __( 'E-E-A-T & độ tin cậy', 'nguyentu-seo-qa-gate' ),
				'max'     => 10,
				'php_max' => 0,
				'ai_max'  => 10,
			),
			'aeo_geo'         => array(
				'label'   => __( 'AEO/GEO/FAQ', 'nguyentu-seo-qa-gate' ),
				'max'     => 5,
				'php_max' => 2,
				'ai_max'  => 3,
			),
			'technical'       => array(
				'label'   => __( 'Technical SEO & Schema', 'nguyentu-seo-qa-gate' ),
				'max'     => 5,
				'php_max' => 5,
				'ai_max'  => 0,
			),
			'cta'             => array(
				'label'   => __( 'CTA & chuyển đổi', 'nguyentu-seo-qa-gate' ),
				'max'     => 5,
				'php_max' => 2,
				'ai_max'  => 3,
			),
		);
	}

	/**
	 * AI parts: key => ai_max (only ai_max > 0).
	 *
	 * @return array
	 */
	public static function ai_parts(): array {
		$out = array();
		foreach ( self::criteria() as $key => $c ) {
			if ( $c['ai_max'] > 0 ) {
				$out[ $key ] = (float) $c['ai_max'];
			}
		}
		return $out;
	}

	/**
	 * PHP parts: key => php_max (only php_max > 0).
	 *
	 * @return array
	 */
	public static function php_parts(): array {
		$out = array();
		foreach ( self::criteria() as $key => $c ) {
			if ( $c['php_max'] > 0 ) {
				$out[ $key ] = (float) $c['php_max'];
			}
		}
		return $out;
	}

	/**
	 * Map a final score to a class.
	 *
	 * @param float $score 0..100.
	 * @return string
	 */
	public static function classify( float $score ): string {
		$score = round( $score, 2 );
		if ( $score >= 95 ) {
			return self::STATUS_EXCELLENT;
		}
		if ( $score >= 85 ) {
			return self::STATUS_PASS;
		}
		if ( $score >= 75 ) {
			return self::STATUS_NEEDS_OPTIMIZATION;
		}
		if ( $score >= 60 ) {
			return self::STATUS_NEEDS_REVISION;
		}
		return self::STATUS_FAIL;
	}

	/**
	 * Status labels (vi).
	 *
	 * @return array
	 */
	public static function statuses(): array {
		return array(
			self::STATUS_EXCELLENT          => __( 'Xuất sắc (95–100)', 'nguyentu-seo-qa-gate' ),
			self::STATUS_PASS               => __( 'Đạt (85–94)', 'nguyentu-seo-qa-gate' ),
			self::STATUS_NEEDS_OPTIMIZATION => __( 'Cần tối ưu (75–84)', 'nguyentu-seo-qa-gate' ),
			self::STATUS_NEEDS_REVISION     => __( 'Cần viết lại (60–74)', 'nguyentu-seo-qa-gate' ),
			self::STATUS_FAIL               => __( 'Không đạt (<60)', 'nguyentu-seo-qa-gate' ),
			self::STATUS_PENDING_REVIEW     => __( 'Chờ AI/biên tập chấm phần còn thiếu', 'nguyentu-seo-qa-gate' ),
			self::STATUS_HOLD               => __( 'Tạm giữ (bị chặn hoặc hết lượt sửa)', 'nguyentu-seo-qa-gate' ),
		);
	}

	/**
	 * Critical codes with vi labels.
	 *
	 * @return array
	 */
	public static function critical_codes(): array {
		return array(
			'BUSINESS_PHONE_WRONG'      => __( 'Sai số điện thoại doanh nghiệp', 'nguyentu-seo-qa-gate' ),
			'BUSINESS_ADDRESS_WRONG'    => __( 'Sai địa chỉ doanh nghiệp', 'nguyentu-seo-qa-gate' ),
			'BUSINESS_PRICE_WRONG'      => __( 'Sai giá thuê của doanh nghiệp', 'nguyentu-seo-qa-gate' ),
			'BUSINESS_DEPRECATED_VALUE' => __( 'Dùng thông tin doanh nghiệp đã cũ/ngừng sử dụng', 'nguyentu-seo-qa-gate' ),
			'FABRICATED_LEGAL'          => __( 'Bịa đặt thông tin pháp lý/quy định', 'nguyentu-seo-qa-gate' ),
			'WRONG_LANGUAGE'            => __( 'Sai ngôn ngữ bài viết', 'nguyentu-seo-qa-gate' ),
			'INTENT_CANNIBALIZATION'    => __( 'Ăn thịt từ khóa / trùng search intent với URL chính', 'nguyentu-seo-qa-gate' ),
			'LINK_404'                  => __( 'Liên kết nội bộ bị lỗi 404/410', 'nguyentu-seo-qa-gate' ),
			'CANONICAL_WRONG'           => __( 'Canonical trỏ sai URL', 'nguyentu-seo-qa-gate' ),
			'NOINDEX_UNINTENDED'        => __( 'Noindex ngoài ý muốn', 'nguyentu-seo-qa-gate' ),
			'COPIED_CONTENT'            => __( 'Nội dung sao chép/trùng hoàn toàn', 'nguyentu-seo-qa-gate' ),
			'PARA_MULTI_LINK'           => __( 'Một đoạn văn có hơn 1 liên kết nội bộ', 'nguyentu-seo-qa-gate' ),
			'WORD_COUNT_OUT_OF_RANGE'   => __( 'Số từ của bài mới ngoài khoảng 1500–5000', 'nguyentu-seo-qa-gate' ),
		);
	}

	/**
	 * Critical codes AI reviews may submit.
	 *
	 * @return string[]
	 */
	public static function ai_critical_codes(): array {
		return array(
			'FABRICATED_LEGAL',
			'INTENT_CANNIBALIZATION',
			'COPIED_CONTENT',
			'BUSINESS_ADDRESS_WRONG',
			'BUSINESS_PHONE_WRONG',
			'BUSINESS_PRICE_WRONG',
			'WRONG_LANGUAGE',
		);
	}

	/**
	 * One short vi instruction per AI part.
	 *
	 * @return array
	 */
	public static function ai_rubric(): array {
		return array(
			'title'           => __( 'Title hấp dẫn, đúng intent, tự nhiên, không nhồi từ khóa, khác biệt với đối thủ (0–4).', 'nguyentu-seo-qa-gate' ),
			'meta'            => __( 'Meta mô tả đúng nội dung, có lợi ích và lời kêu gọi, khuyến khích click (0–4).', 'nguyentu-seo-qa-gate' ),
			'search_intent'   => __( 'Bài đáp ứng đúng và đủ ý định tìm kiếm của từ khóa chính ngay từ đầu (0–10).', 'nguyentu-seo-qa-gate' ),
			'content_quality' => __( 'Hữu ích, chính xác, có thông tin cụ thể, không lan man, không văn mẫu AI (0–10).', 'nguyentu-seo-qa-gate' ),
			'uniqueness'      => __( 'Có góc nhìn/kinh nghiệm riêng, không sao chép hay viết lại bài khác (0–4).', 'nguyentu-seo-qa-gate' ),
			'semantic'        => __( 'Bao phủ thực thể, chủ đề con và từ liên quan một cách tự nhiên (0–5).', 'nguyentu-seo-qa-gate' ),
			'internal_links'  => __( 'Liên kết nội bộ đúng ngữ cảnh, anchor tự nhiên, dẫn về hub/silo phù hợp (0–3).', 'nguyentu-seo-qa-gate' ),
			'eeat'            => __( 'Thể hiện trải nghiệm thực tế, chuyên môn, thông tin doanh nghiệp đúng, không bịa pháp lý (0–10).', 'nguyentu-seo-qa-gate' ),
			'aeo_geo'         => __( 'Có câu trả lời trực tiếp, FAQ hữu ích, dễ được AI/Google trích dẫn (0–3).', 'nguyentu-seo-qa-gate' ),
			'cta'             => __( 'CTA rõ ràng, đúng thông tin liên hệ, đặt ở vị trí hợp lý, không spam (0–3).', 'nguyentu-seo-qa-gate' ),
		);
	}

	/**
	 * Compact rule summary for GET /rules and the get-rules ability.
	 *
	 * @return array
	 */
	public static function summary(): array {
		$criteria = array();
		foreach ( self::criteria() as $key => $c ) {
			$criteria[ $key ] = array( $c['label'], $c['max'], $c['php_max'], $c['ai_max'] );
		}

		$threshold = 85;
		try {
			$threshold = (float) Settings::get( 'threshold' );
		} catch ( \Throwable $e ) {
			$threshold = 85;
		}

		$max_rounds = 3;
		try {
			$max_rounds = (int) Settings::get( 'max_rounds' );
		} catch ( \Throwable $e ) {
			$max_rounds = 3;
		}

		$max_id = Legacy::max_post_id();
		if ( $max_id > 0 ) {
			/* translators: %d: highest legacy post ID. */
			$legacy_rule = sprintf( __( 'Bài có ID ≤ %d là LEGACY: không bao giờ bị chặn/sửa, chỉ QA khi được yêu cầu và luôn ở chế độ tư vấn', 'nguyentu-seo-qa-gate' ), $max_id );
		} else {
			$legacy_rule = __( 'Bài có trước khi kích hoạt plugin là LEGACY: không bao giờ bị chặn/sửa, chỉ QA ở chế độ tư vấn', 'nguyentu-seo-qa-gate' );
		}

		return array(
			'version'           => defined( 'NTQA_VERSION' ) ? NTQA_VERSION : '',
			'criteria_fields'   => array( 'label', 'max', 'php_max', 'ai_max' ),
			'criteria'          => $criteria,
			'thresholds'        => array(
				'publish' => $threshold,
				'classes' => array(
					self::STATUS_EXCELLENT          => 95,
					self::STATUS_PASS               => 85,
					self::STATUS_NEEDS_OPTIMIZATION => 75,
					self::STATUS_NEEDS_REVISION     => 60,
					self::STATUS_FAIL               => 0,
				),
			),
			'statuses'          => self::statuses(),
			'critical'          => self::critical_codes(),
			'ai_critical_codes' => self::ai_critical_codes(),
			'ai_rubric'         => self::ai_rubric(),
			'rules'             => array(
				__( 'Mỗi đoạn văn tối đa 1 liên kết nội bộ', 'nguyentu-seo-qa-gate' ),
				__( 'Không kiểm tra hình ảnh', 'nguyentu-seo-qa-gate' ),
				$legacy_rule,
				__( 'Không tự sửa nội dung, không tự cắt title/meta', 'nguyentu-seo-qa-gate' ),
				__( 'Timeout/403/429/5xx không phải 404', 'nguyentu-seo-qa-gate' ),
				__( 'Chỉ lỗi critical đã xác nhận mới chặn; lỗi nghi ngờ chỉ cảnh báo', 'nguyentu-seo-qa-gate' ),
				__( 'Critical do AI gửi phải có bằng chứng ≥ 20 ký tự', 'nguyentu-seo-qa-gate' ),
			),
			'workflow'          => array(
				__( '1. Gọi validate-content với bản nháp để lấy điểm PHP, lỗi và content_hash.', 'nguyentu-seo-qa-gate' ),
				__( '2. Sửa mọi lỗi critical/error theo where/current/required/fix.', 'nguyentu-seo-qa-gate' ),
				__( '3. Chấm các phần AI theo ai_rubric và gửi submit-review kèm đúng content_hash của bản đã sửa.', 'nguyentu-seo-qa-gate' ),
				__( '4. Lưu bài rồi gọi validate để xác nhận điểm cuối cùng.', 'nguyentu-seo-qa-gate' ),
				/* translators: %d: max rounds. */
				sprintf( __( '5. Tối đa %d vòng bị chặn; sau đó bài chuyển HOLD và cần biên tập viên xử lý.', 'nguyentu-seo-qa-gate' ), max( 1, $max_rounds ) ),
			),
			'max_rounds'        => max( 1, $max_rounds ),
		);
	}
}
