<?php
/**
 * Dependency-free QR code generator (byte mode, versions 1–40, ECC L/M/Q/H).
 *
 * The algorithm is ported to PHP from Project Nayuki's MIT-licensed "QR Code generator library"
 * reference implementation (https://www.nayuki.io/page/qr-code-generator-library).
 *
 * @package Kapiyo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WPEG_QR {

	const ECC_L = 0;
	const ECC_M = 1;
	const ECC_Q = 2;
	const ECC_H = 3;

	/** ECC values used in the format bits (L=1, M=0, Q=3, H=2). */
	private static $format_bits = array( 1, 0, 3, 2 );

	private static $ecc_codewords_per_block = array(
		array( -1, 7, 10, 15, 20, 26, 18, 20, 24, 30, 18, 20, 24, 26, 30, 22, 24, 28, 30, 28, 28, 28, 28, 30, 30, 26, 28, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30 ),
		array( -1, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26, 26, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28 ),
		array( -1, 13, 22, 18, 26, 18, 24, 18, 22, 20, 24, 28, 26, 24, 20, 30, 24, 28, 28, 26, 30, 28, 30, 30, 30, 30, 28, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30 ),
		array( -1, 17, 28, 22, 16, 22, 28, 26, 26, 24, 28, 24, 28, 22, 24, 24, 30, 28, 28, 26, 28, 30, 24, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30 ),
	);

	private static $num_error_correction_blocks = array(
		array( -1, 1, 1, 1, 1, 1, 2, 2, 2, 2, 4, 4, 4, 4, 4, 6, 6, 6, 6, 7, 8, 8, 9, 9, 10, 12, 12, 12, 13, 14, 15, 16, 17, 18, 19, 19, 20, 21, 22, 24, 25 ),
		array( -1, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16, 17, 17, 18, 20, 21, 23, 25, 26, 28, 29, 31, 33, 35, 37, 38, 40, 43, 45, 47, 49 ),
		array( -1, 1, 1, 2, 2, 4, 4, 6, 6, 8, 8, 8, 10, 12, 16, 12, 17, 16, 18, 21, 20, 23, 23, 25, 27, 29, 34, 34, 35, 38, 40, 43, 45, 48, 51, 53, 56, 59, 62, 65, 68 ),
		array( -1, 1, 1, 2, 4, 4, 4, 5, 6, 8, 8, 11, 11, 16, 16, 18, 16, 19, 21, 25, 25, 25, 34, 30, 32, 35, 37, 40, 42, 45, 48, 51, 54, 57, 60, 63, 66, 70, 74, 77, 81 ),
	);

	private $size;
	private $version;
	private $ecl;
	private $modules  = array();
	private $function = array();

	/**
	 * Encodes text into a QR matrix. Returns $matrix[y][x] = true (dark) / false (light).
	 */
	public static function matrix( $text, $ecl = self::ECC_M ) {
		$data = array_values( unpack( 'C*', (string) $text ) ?: array() );
		$qr   = new self();
		$qr->encode( $data, $ecl );
		return $qr->modules;
	}

	/** SVG output (single path, scalable). */
	public static function svg( $text, $args = array() ) {
		$args   = array_merge( array( 'ecl' => self::ECC_M, 'margin' => 4, 'dark' => '#000000', 'light' => '#ffffff' ), $args );
		$m      = self::matrix( $text, $args['ecl'] );
		$n      = count( $m );
		$margin = (int) $args['margin'];
		$full   = $n + $margin * 2;
		$path   = '';
		for ( $y = 0; $y < $n; $y++ ) {
			for ( $x = 0; $x < $n; $x++ ) {
				if ( $m[ $y ][ $x ] ) {
					$path .= 'M' . ( $x + $margin ) . ',' . ( $y + $margin ) . 'h1v1h-1z';
				}
			}
		}
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $full . ' ' . $full . '" width="' . ( $full * 8 ) . '" height="' . ( $full * 8 ) . '" shape-rendering="crispEdges">'
			. '<rect width="100%" height="100%" fill="' . $args['light'] . '"/>'
			. '<path d="' . $path . '" fill="' . $args['dark'] . '"/></svg>';
	}

	/** PNG output (requires GD). Returns false without GD. */
	public static function png( $text, $args = array() ) {
		if ( ! function_exists( 'imagecreate' ) ) {
			return false;
		}
		$args   = array_merge( array( 'ecl' => self::ECC_M, 'margin' => 4, 'scale' => 10 ), $args );
		$m      = self::matrix( $text, $args['ecl'] );
		$n      = count( $m );
		$scale  = max( 1, (int) $args['scale'] );
		$margin = (int) $args['margin'];
		$px     = ( $n + $margin * 2 ) * $scale;
		$img    = imagecreate( $px, $px );
		$white  = imagecolorallocate( $img, 255, 255, 255 );
		$black  = imagecolorallocate( $img, 0, 0, 0 );
		imagefill( $img, 0, 0, $white );
		for ( $y = 0; $y < $n; $y++ ) {
			for ( $x = 0; $x < $n; $x++ ) {
				if ( $m[ $y ][ $x ] ) {
					$x0 = ( $x + $margin ) * $scale;
					$y0 = ( $y + $margin ) * $scale;
					imagefilledrectangle( $img, $x0, $y0, $x0 + $scale - 1, $y0 + $scale - 1, $black );
				}
			}
		}
		ob_start();
		imagepng( $img );
		$png = ob_get_clean();
		imagedestroy( $img );
		return $png;
	}

	/** Data URI for Dompdf / email (PNG when possible, otherwise SVG). */
	public static function data_uri( $text, $args = array() ) {
		$png = self::png( $text, $args );
		if ( false !== $png ) {
			return 'data:image/png;base64,' . base64_encode( $png );
		}
		return 'data:image/svg+xml;base64,' . base64_encode( self::svg( $text, $args ) );
	}

	/* ------------------------------------------------------------------ */

	private function encode( array $data, $ecl ) {
		$ecl     = max( 0, min( 3, (int) $ecl ) );
		$version = 0;
		$bits_needed = 0;
		for ( $v = 1; $v <= 40; $v++ ) {
			$cap         = self::num_data_codewords( $v, $ecl ) * 8;
			$cc_bits     = $v <= 9 ? 8 : 16;
			$bits_needed = 4 + $cc_bits + count( $data ) * 8;
			if ( count( $data ) < ( 1 << $cc_bits ) && $bits_needed <= $cap ) {
				$version = $v;
				break;
			}
		}
		if ( ! $version ) {
			throw new InvalidArgumentException( 'QR data is too long.' );
		}
		// Boost the error correction level while the data still fits.
		foreach ( array( self::ECC_M, self::ECC_Q, self::ECC_H ) as $new ) {
			if ( $new > $ecl && $bits_needed <= self::num_data_codewords( $version, $new ) * 8 ) {
				$ecl = $new;
			}
		}

		$this->version = $version;
		$this->ecl     = $ecl;
		$this->size    = $version * 4 + 17;

		// Bit stream.
		$bb = array();
		self::append_bits( $bb, 4, 4 );
		self::append_bits( $bb, count( $data ), $version <= 9 ? 8 : 16 );
		foreach ( $data as $b ) {
			self::append_bits( $bb, $b, 8 );
		}
		$cap = self::num_data_codewords( $version, $ecl ) * 8;
		self::append_bits( $bb, 0, min( 4, $cap - count( $bb ) ) );
		self::append_bits( $bb, 0, ( 8 - count( $bb ) % 8 ) % 8 );
		for ( $pad = 0xEC; count( $bb ) < $cap; $pad ^= 0xEC ^ 0x11 ) {
			self::append_bits( $bb, $pad, 8 );
		}
		$codewords = array_fill( 0, intdiv( count( $bb ), 8 ), 0 );
		foreach ( $bb as $i => $bit ) {
			$codewords[ $i >> 3 ] |= $bit << ( 7 - ( $i & 7 ) );
		}

		$row            = array_fill( 0, $this->size, false );
		$this->modules  = array_fill( 0, $this->size, $row );
		$this->function = array_fill( 0, $this->size, $row );

		$this->draw_function_patterns();
		$all = $this->add_ecc_and_interleave( $codewords );
		$this->draw_codewords( $all );

		$best_mask    = 0;
		$best_penalty = PHP_INT_MAX;
		for ( $mask = 0; $mask < 8; $mask++ ) {
			$this->apply_mask( $mask );
			$this->draw_format_bits( $mask );
			$p = $this->penalty();
			if ( $p < $best_penalty ) {
				$best_mask    = $mask;
				$best_penalty = $p;
			}
			$this->apply_mask( $mask ); // geri al (XOR).
		}
		$this->apply_mask( $best_mask );
		$this->draw_format_bits( $best_mask );
	}

	private static function append_bits( array &$bb, $val, $len ) {
		for ( $i = $len - 1; $i >= 0; $i-- ) {
			$bb[] = ( $val >> $i ) & 1;
		}
	}

	private static function num_raw_data_modules( $ver ) {
		$result = ( 16 * $ver + 128 ) * $ver + 64;
		if ( $ver >= 2 ) {
			$num_align = intdiv( $ver, 7 ) + 2;
			$result   -= ( 25 * $num_align - 10 ) * $num_align - 55;
			if ( $ver >= 7 ) {
				$result -= 36;
			}
		}
		return $result;
	}

	private static function num_data_codewords( $ver, $ecl ) {
		return intdiv( self::num_raw_data_modules( $ver ), 8 )
			- self::$ecc_codewords_per_block[ $ecl ][ $ver ] * self::$num_error_correction_blocks[ $ecl ][ $ver ];
	}

	private function set_function( $x, $y, $dark ) {
		$this->modules[ $y ][ $x ]  = (bool) $dark;
		$this->function[ $y ][ $x ] = true;
	}

	private function draw_function_patterns() {
		$s = $this->size;
		for ( $i = 0; $i < $s; $i++ ) {
			$this->set_function( 6, $i, 0 === $i % 2 );
			$this->set_function( $i, 6, 0 === $i % 2 );
		}
		$this->draw_finder( 3, 3 );
		$this->draw_finder( $s - 4, 3 );
		$this->draw_finder( 3, $s - 4 );

		$pos = $this->alignment_positions();
		$n   = count( $pos );
		for ( $i = 0; $i < $n; $i++ ) {
			for ( $j = 0; $j < $n; $j++ ) {
				if ( ( 0 === $i && 0 === $j ) || ( 0 === $i && $n - 1 === $j ) || ( $n - 1 === $i && 0 === $j ) ) {
					continue;
				}
				for ( $dy = -2; $dy <= 2; $dy++ ) {
					for ( $dx = -2; $dx <= 2; $dx++ ) {
						$this->set_function( $pos[ $i ] + $dx, $pos[ $j ] + $dy, 1 !== max( abs( $dx ), abs( $dy ) ) );
					}
				}
			}
		}
		$this->draw_format_bits( 0 );
		$this->draw_version();
	}

	private function draw_finder( $x, $y ) {
		for ( $dy = -4; $dy <= 4; $dy++ ) {
			for ( $dx = -4; $dx <= 4; $dx++ ) {
				$dist = max( abs( $dx ), abs( $dy ) );
				$xx   = $x + $dx;
				$yy   = $y + $dy;
				if ( $xx >= 0 && $xx < $this->size && $yy >= 0 && $yy < $this->size ) {
					$this->set_function( $xx, $yy, 2 !== $dist && 4 !== $dist );
				}
			}
		}
	}

	private function alignment_positions() {
		$ver = $this->version;
		if ( 1 === $ver ) {
			return array();
		}
		$num_align = intdiv( $ver, 7 ) + 2;
		$step      = ( 32 === $ver ) ? 26 : (int) ceil( ( $ver * 4 + 4 ) / ( $num_align * 2 - 2 ) ) * 2;
		$result    = array();
		for ( $i = 0, $pos = $this->size - 7; $i < $num_align - 1; $i++, $pos -= $step ) {
			array_unshift( $result, $pos );
		}
		array_unshift( $result, 6 );
		return $result;
	}

	private function draw_format_bits( $mask ) {
		$data = ( self::$format_bits[ $this->ecl ] << 3 ) | $mask;
		$rem  = $data;
		for ( $i = 0; $i < 10; $i++ ) {
			$rem = ( $rem << 1 ) ^ ( ( $rem >> 9 ) * 0x537 );
		}
		$bits = ( ( $data << 10 ) | $rem ) ^ 0x5412;
		$s    = $this->size;

		for ( $i = 0; $i <= 5; $i++ ) {
			$this->set_function( 8, $i, ( $bits >> $i ) & 1 );
		}
		$this->set_function( 8, 7, ( $bits >> 6 ) & 1 );
		$this->set_function( 8, 8, ( $bits >> 7 ) & 1 );
		$this->set_function( 7, 8, ( $bits >> 8 ) & 1 );
		for ( $i = 9; $i < 15; $i++ ) {
			$this->set_function( 14 - $i, 8, ( $bits >> $i ) & 1 );
		}
		for ( $i = 0; $i < 8; $i++ ) {
			$this->set_function( $s - 1 - $i, 8, ( $bits >> $i ) & 1 );
		}
		for ( $i = 8; $i < 15; $i++ ) {
			$this->set_function( 8, $s - 15 + $i, ( $bits >> $i ) & 1 );
		}
		$this->set_function( 8, $s - 8, true );
	}

	private function draw_version() {
		if ( $this->version < 7 ) {
			return;
		}
		$rem = $this->version;
		for ( $i = 0; $i < 12; $i++ ) {
			$rem = ( $rem << 1 ) ^ ( ( $rem >> 11 ) * 0x1F25 );
		}
		$bits = ( $this->version << 12 ) | $rem;
		for ( $i = 0; $i < 18; $i++ ) {
			$bit = ( $bits >> $i ) & 1;
			$a   = $this->size - 11 + $i % 3;
			$b   = intdiv( $i, 3 );
			$this->set_function( $a, $b, $bit );
			$this->set_function( $b, $a, $bit );
		}
	}

	private function add_ecc_and_interleave( array $data ) {
		$ver        = $this->version;
		$num_blocks = self::$num_error_correction_blocks[ $this->ecl ][ $ver ];
		$ecc_len    = self::$ecc_codewords_per_block[ $this->ecl ][ $ver ];
		$raw        = intdiv( self::num_raw_data_modules( $ver ), 8 );
		$num_short  = $num_blocks - $raw % $num_blocks;
		$short_len  = intdiv( $raw, $num_blocks );

		$divisor = self::rs_divisor( $ecc_len );
		$blocks  = array();
		for ( $i = 0, $k = 0; $i < $num_blocks; $i++ ) {
			$len = $short_len - $ecc_len + ( $i < $num_short ? 0 : 1 );
			$dat = array_slice( $data, $k, $len );
			$k  += $len;
			$ecc = self::rs_remainder( $dat, $divisor );
			if ( $i < $num_short ) {
				$dat[] = 0;
			}
			$blocks[] = array_merge( $dat, $ecc );
		}

		$result = array();
		$blen   = count( $blocks[0] );
		for ( $i = 0; $i < $blen; $i++ ) {
			foreach ( $blocks as $j => $block ) {
				if ( $i !== $short_len - $ecc_len || $j >= $num_short ) {
					$result[] = $block[ $i ];
				}
			}
		}
		return $result;
	}

	private static function rs_divisor( $degree ) {
		$result              = array_fill( 0, $degree, 0 );
		$result[ $degree - 1 ] = 1;
		$root                = 1;
		for ( $i = 0; $i < $degree; $i++ ) {
			for ( $j = 0; $j < $degree; $j++ ) {
				$result[ $j ] = self::rs_mul( $result[ $j ], $root );
				if ( $j + 1 < $degree ) {
					$result[ $j ] ^= $result[ $j + 1 ];
				}
			}
			$root = self::rs_mul( $root, 0x02 );
		}
		return $result;
	}

	private static function rs_remainder( array $data, array $divisor ) {
		$result = array_fill( 0, count( $divisor ), 0 );
		foreach ( $data as $b ) {
			$factor   = $b ^ array_shift( $result );
			$result[] = 0;
			foreach ( $divisor as $i => $coef ) {
				$result[ $i ] ^= self::rs_mul( $coef, $factor );
			}
		}
		return $result;
	}

	private static function rs_mul( $x, $y ) {
		$z = 0;
		for ( $i = 7; $i >= 0; $i-- ) {
			$z  = ( $z << 1 ) ^ ( ( $z >> 7 ) * 0x11D );
			$z ^= ( ( $y >> $i ) & 1 ) * $x;
		}
		return $z & 0xFF;
	}

	private function draw_codewords( array $data ) {
		$s     = $this->size;
		$total = count( $data ) * 8;
		$i     = 0;
		for ( $right = $s - 1; $right >= 1; $right -= 2 ) {
			if ( 6 === $right ) {
				$right = 5;
			}
			for ( $vert = 0; $vert < $s; $vert++ ) {
				for ( $j = 0; $j < 2; $j++ ) {
					$x      = $right - $j;
					$upward = 0 === ( ( $right + 1 ) & 2 );
					$y      = $upward ? $s - 1 - $vert : $vert;
					if ( ! $this->function[ $y ][ $x ] && $i < $total ) {
						$this->modules[ $y ][ $x ] = (bool) ( ( $data[ $i >> 3 ] >> ( 7 - ( $i & 7 ) ) ) & 1 );
						$i++;
					}
				}
			}
		}
	}

	private function apply_mask( $mask ) {
		$s = $this->size;
		for ( $y = 0; $y < $s; $y++ ) {
			for ( $x = 0; $x < $s; $x++ ) {
				if ( $this->function[ $y ][ $x ] ) {
					continue;
				}
				switch ( $mask ) {
					case 0: $inv = 0 === ( $x + $y ) % 2; break;
					case 1: $inv = 0 === $y % 2; break;
					case 2: $inv = 0 === $x % 3; break;
					case 3: $inv = 0 === ( $x + $y ) % 3; break;
					case 4: $inv = 0 === ( intdiv( $x, 3 ) + intdiv( $y, 2 ) ) % 2; break;
					case 5: $inv = 0 === ( $x * $y % 2 + $x * $y % 3 ); break;
					case 6: $inv = 0 === ( $x * $y % 2 + $x * $y % 3 ) % 2; break;
					default: $inv = 0 === ( ( $x + $y ) % 2 + $x * $y % 3 ) % 2; break;
				}
				if ( $inv ) {
					$this->modules[ $y ][ $x ] = ! $this->modules[ $y ][ $x ];
				}
			}
		}
	}

	private function penalty() {
		$s = $this->size;
		$m = $this->modules;
		$p = 0;

		// Rules 1 and 3: rows and columns.
		for ( $pass = 0; $pass < 2; $pass++ ) {
			for ( $a = 0; $a < $s; $a++ ) {
				$line = array();
				for ( $b = 0; $b < $s; $b++ ) {
					$line[] = $pass ? $m[ $b ][ $a ] : $m[ $a ][ $b ];
				}
				$run = 1;
				for ( $b = 1; $b <= $s; $b++ ) {
					if ( $b < $s && $line[ $b ] === $line[ $b - 1 ] ) {
						$run++;
					} else {
						if ( $run >= 5 ) {
							$p += 3 + ( $run - 5 );
						}
						$run = 1;
					}
				}
				$str = '0000' . implode( '', array_map( 'intval', $line ) ) . '0000';
				$p  += 40 * ( substr_count( $str, '10111010000' ) + substr_count( $str, '00001011101' ) );
			}
		}
		// Kural 2: 2x2 bloklar.
		for ( $y = 0; $y < $s - 1; $y++ ) {
			for ( $x = 0; $x < $s - 1; $x++ ) {
				$c = $m[ $y ][ $x ];
				if ( $c === $m[ $y ][ $x + 1 ] && $c === $m[ $y + 1 ][ $x ] && $c === $m[ $y + 1 ][ $x + 1 ] ) {
					$p += 3;
				}
			}
		}
		// Rule 4: dark module ratio.
		$dark = 0;
		foreach ( $m as $row ) {
			$dark += count( array_filter( $row ) );
		}
		$total = $s * $s;
		$k     = (int) ceil( abs( $dark * 20 - $total * 10 ) / $total ) - 1;
		$p    += max( 0, $k ) * 10;
		return $p;
	}
}
