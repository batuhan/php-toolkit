<?php

namespace WordPress\PhpGitServer;

class Jwt {
	public static function sign( $claims, $private_key_pem, $options = array() ) {
		$algorithm = $options['algorithm'] ?? self::detect_algorithm( $private_key_pem );
		$header    = array(
			'alg' => $algorithm,
			'typ' => 'JWT',
		);

		$signing_input = self::base64url_encode( json_encode( $header ) ) . '.' . self::base64url_encode( json_encode( $claims ) );
		$openssl_alg   = self::openssl_algorithm( $algorithm );
		$signature     = '';
		if ( ! openssl_sign( $signing_input, $signature, $private_key_pem, $openssl_alg ) ) {
			throw new PhpGitServerException( 'Failed to sign JWT' );
		}
		if ( 'ES256' === $algorithm ) {
			$signature = self::ecdsa_der_to_raw( $signature, 32 );
		}

		return $signing_input . '.' . self::base64url_encode( $signature );
	}

	public static function verify( $jwt, $public_keys, $options = array() ) {
		$parts = explode( '.', $jwt );
		if ( 3 !== count( $parts ) ) {
			throw new PhpGitServerException( 'JWT must contain three segments' );
		}

		$header        = self::json_segment( $parts[0] );
		$claims        = self::json_segment( $parts[1] );
		$signature     = self::base64url_decode( $parts[2] );
		$algorithm     = $header['alg'] ?? null;
		$signing_input = $parts[0] . '.' . $parts[1];

		if ( ! in_array( $algorithm, array( 'RS256', 'ES256' ), true ) ) {
			throw new PhpGitServerException( 'Unsupported JWT algorithm' );
		}
		if ( 'ES256' === $algorithm ) {
			$signature = self::ecdsa_raw_to_der( $signature );
		}

		if ( is_string( $public_keys ) ) {
			$public_keys = array( $public_keys );
		}

		$verified = false;
		foreach ( $public_keys as $public_key ) {
			$result = openssl_verify( $signing_input, $signature, $public_key, self::openssl_algorithm( $algorithm ) );
			if ( 1 === $result ) {
				$verified = true;
				break;
			}
		}
		if ( ! $verified ) {
			throw new PhpGitServerException( 'JWT signature verification failed' );
		}

		self::validate_claims( $claims, $options );

		return $claims;
	}

	public static function decode_unverified( $jwt ) {
		$parts = explode( '.', $jwt );
		if ( count( $parts ) < 2 ) {
			throw new PhpGitServerException( 'JWT must contain at least two segments' );
		}

		return self::json_segment( $parts[1] );
	}

	public static function validate_claims( $claims, $options = array() ) {
		$now = $options['now'] ?? time();
		if ( ( $options['require_exp'] ?? true ) && ! isset( $claims['exp'] ) ) {
			throw new PhpGitServerException( 'JWT exp claim is required' );
		}
		if ( isset( $claims['exp'] ) && $claims['exp'] < $now ) {
			throw new PhpGitServerException( 'JWT has expired' );
		}
		if ( isset( $claims['nbf'] ) && $claims['nbf'] > $now ) {
			throw new PhpGitServerException( 'JWT is not valid yet' );
		}
		if ( isset( $options['repo'] ) ) {
			if ( ! isset( $claims['repo'] ) ) {
				throw new PhpGitServerException( 'JWT repo claim is required' );
			}
			if ( $options['repo'] !== $claims['repo'] ) {
				throw new PhpGitServerException( 'JWT repo claim does not match requested repository' );
			}
		}
		if ( isset( $options['scope'] ) && ! self::has_scope( $claims, $options['scope'] ) ) {
			throw new PhpGitServerException( 'JWT does not include required scope' );
		}
	}

	public static function has_scope( $claims, $scope ) {
		$scopes = $claims['scopes'] ?? array();
		if ( ! is_array( $scopes ) ) {
			throw new PhpGitServerException( 'JWT scopes claim must be an array' );
		}
		if ( 'git:read' === $scope && in_array( 'git:write', $scopes, true ) ) {
			return true;
		}

		return in_array( $scope, $scopes, true );
	}

	public static function base64url_encode( $bytes ) {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}

	public static function base64url_decode( $encoded ) {
		$padded = strtr( $encoded, '-_', '+/' );
		$padded .= str_repeat( '=', ( 4 - strlen( $padded ) % 4 ) % 4 );

		return base64_decode( $padded );
	}

	private static function json_segment( $segment ) {
		$value = json_decode( self::base64url_decode( $segment ), true );
		if ( ! is_array( $value ) ) {
			throw new PhpGitServerException( 'Invalid JWT JSON segment' );
		}

		return $value;
	}

	private static function detect_algorithm( $private_key_pem ) {
		$key = openssl_pkey_get_private( $private_key_pem );
		if ( false === $key ) {
			throw new PhpGitServerException( 'Invalid private key PEM' );
		}
		$details = openssl_pkey_get_details( $key );
		if ( OPENSSL_KEYTYPE_RSA === $details['type'] ) {
			return 'RS256';
		}
		if ( OPENSSL_KEYTYPE_EC === $details['type'] ) {
			return 'ES256';
		}

		throw new PhpGitServerException( 'Unsupported private key type' );
	}

	private static function openssl_algorithm( $algorithm ) {
		switch ( $algorithm ) {
			case 'RS256':
			case 'ES256':
				return OPENSSL_ALGO_SHA256;
		}

		throw new PhpGitServerException( 'Unsupported JWT algorithm' );
	}

	private static function ecdsa_der_to_raw( $der, $part_length ) {
		$offset = 0;
		if ( 0x30 !== ord( $der[ $offset++ ] ) ) {
			throw new PhpGitServerException( 'Invalid ECDSA DER signature' );
		}
		self::read_der_length( $der, $offset );
		$r = self::read_der_integer( $der, $offset );
		$s = self::read_der_integer( $der, $offset );

		return str_pad( ltrim( $r, "\x00" ), $part_length, "\x00", STR_PAD_LEFT ) .
			str_pad( ltrim( $s, "\x00" ), $part_length, "\x00", STR_PAD_LEFT );
	}

	private static function ecdsa_raw_to_der( $raw ) {
		$part_length = (int) ( strlen( $raw ) / 2 );
		$r           = self::der_integer( substr( $raw, 0, $part_length ) );
		$s           = self::der_integer( substr( $raw, $part_length ) );
		$body        = $r . $s;

		return "\x30" . self::der_length( strlen( $body ) ) . $body;
	}

	private static function read_der_integer( $der, &$offset ) {
		if ( 0x02 !== ord( $der[ $offset++ ] ) ) {
			throw new PhpGitServerException( 'Invalid ECDSA DER integer' );
		}
		$length = self::read_der_length( $der, $offset );
		$value  = substr( $der, $offset, $length );
		$offset += $length;

		return $value;
	}

	private static function read_der_length( $der, &$offset ) {
		$length = ord( $der[ $offset++ ] );
		if ( $length < 0x80 ) {
			return $length;
		}
		$bytes  = $length & 0x7f;
		$length = 0;
		for ( $i = 0; $i < $bytes; $i++ ) {
			$length = ( $length << 8 ) | ord( $der[ $offset++ ] );
		}

		return $length;
	}

	private static function der_integer( $value ) {
		$value = ltrim( $value, "\x00" );
		if ( '' === $value ) {
			$value = "\x00";
		}
		if ( ord( $value[0] ) & 0x80 ) {
			$value = "\x00" . $value;
		}

		return "\x02" . self::der_length( strlen( $value ) ) . $value;
	}

	private static function der_length( $length ) {
		if ( $length < 0x80 ) {
			return chr( $length );
		}
		$bytes = '';
		while ( $length > 0 ) {
			$bytes  = chr( $length & 0xff ) . $bytes;
			$length = $length >> 8;
		}

		return chr( 0x80 | strlen( $bytes ) ) . $bytes;
	}
}
