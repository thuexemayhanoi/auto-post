<?php
/**
 * Cổng QA. Dùng: php gate/qa.php bai.json [--review=cham.json] [--offline]
 * Mã thoát: 0 = đạt, 1 = bị chặn, 2 = lỗi chạy. Chỉ mã 0 mới được đăng.
 */

namespace NguyenTu\SeoQaGate;

set_error_handler(
	static function ( $no, $msg, $file, $line ) {
		throw new \ErrorException( $msg, 0, $no, $file, $line );
	}
);

function read_json( string $file ): array {
	if ( ! is_file( $file ) ) {
		throw new \RuntimeException( "Không thấy file: $file" );
	}
	$data = json_decode( file_get_contents( $file ), true, 512, JSON_THROW_ON_ERROR );
	if ( ! is_array( $data ) ) {
		throw new \RuntimeException( "File phải là JSON object: $file" );
	}
	return $data;
}

try {
	require __DIR__ . '/wp-shim.php';
	require __DIR__ . '/site/includes/checks/class-check.php';
	foreach ( array_merge( glob( __DIR__ . '/site/includes/*.php' ), glob( __DIR__ . '/site/includes/checks/*.php' ) ) as $f ) {
		require_once $f;
	}

	$article = null;
	$review  = null;
	foreach ( array_slice( $argv, 1 ) as $arg ) {
		if ( '--offline' === $arg ) {
			\QA_Env::$offline = true;
		} elseif ( str_starts_with( $arg, '--review=' ) ) {
			$review = substr( $arg, 9 );
		} elseif ( null === $article && ! str_starts_with( $arg, '--' ) ) {
			$article = $arg;
		} else {
			throw new \RuntimeException( "Tham số lạ: $arg" );
		}
	}
	if ( null === $article ) {
		throw new \RuntimeException( 'Dùng: php gate/qa.php bai.json [--review=cham.json] [--offline]' );
	}

	\QA_Env::$config              = read_json( __DIR__ . '/config.json' );
	\QA_Env::$config['published'] = dirname( __DIR__ ) . '/data/published.json';
	// Lưu qua đúng bộ lọc của site để số điện thoại và giá được chuẩn hóa như trên site.
	\QA_Env::$config['business'] = Business::sanitize( \QA_Env::$config['business'] );

	$data    = read_json( $article );
	\QA_Env::$config['category_links'] = (array) ( $data['category_links'] ?? array() );
	$subject = Subject::from_array( array( 'post_id' => 0, 'status' => 'publish' ) + $data );
	// Thiếu slug thì xét slug sinh từ tiêu đề.
	\QA_Env::$slug = is_string( $data['slug'] ?? '' ) && '' !== ( $data['slug'] ?? '' ) ? $data['slug'] : $subject->slug;

	if ( null !== $review ) {
		$r = read_json( $review );
		if ( ( $r['hash'] ?? '' ) !== $subject->content_hash() ) {
			throw new \RuntimeException( 'Bản chấm không thuộc nội dung này (sai hash). Bài đã sửa thì phải chấm lại.' );
		}
		\QA_Env::$reviews[] = array(
			'hash'     => $r['hash'],
			'reviewer' => (string) ( $r['reviewer'] ?? 'ai' ),
			'data'     => $r,
		);
	}

	$report = Engine::evaluate( $subject, array( 'mode' => 'strict', 'persist' => false, 'legacy' => false ) );
	echo json_encode( $report->to_array( true ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR ), "\n";
	exit( $report->allowed ? 0 : 1 );
} catch ( \Throwable $e ) {
	fwrite( STDERR, 'LỖI CỔNG QA: ' . $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ")\n" );
	exit( 2 );
}
