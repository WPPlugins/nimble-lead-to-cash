<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services\Backup;

use RuntimeException;

/**
 * Writing files to Dropbox, and staying connected while doing it.
 *
 * A Dropbox app access token expires after four hours, so the refresh token is
 * the credential: an access token is minted from it and cached, encrypted, only
 * as long as Dropbox says it is good for. A token pasted in directly still works
 * as a fallback.
 *
 * Files up to 140 MB go in one request. Anything larger goes through Dropbox'
 * upload-session API in 8 MB pieces, since the single request stops at 150 MB.
 */
final class DropboxClient {
	private const SINGLE_LIMIT = 140 * 1024 * 1024;
	private const CHUNK        = 8 * 1024 * 1024;

	public function __construct( private readonly DropboxCredentials $connections ) {}

	/** @return array<string,mixed> Dropbox' metadata for the stored file. */
	/**
	 * @param string $mode       'overwrite' replaces a file of the same name;
	 *                           'add' keeps it. Backup overwrites on purpose -
	 *                           yesterday's copy should give way to today's.
	 *                           A file a person drops into a customer's folder
	 *                           is the opposite case: nobody dragging a drawing
	 *                           in means to destroy the drawing already there,
	 *                           so that path passes 'add' with autorename and
	 *                           gets "tilbud (1).pdf" instead of a loss.
	 * @param bool   $autorename Only consulted when the mode is 'add'.
	 */
	public function upload( string $path, string $bytes, string $mode = 'overwrite', bool $autorename = false ): array {
		if ( strlen( $bytes ) > self::SINGLE_LIMIT ) {
			return $this->uploadInSession( $path, $bytes, $mode, $autorename );
		}
		$response = $this->call(
			'https://content.dropboxapi.com/2/files/upload',
			array(
				'Dropbox-API-Arg' => (string) wp_json_encode( array( 'path' => $path, 'mode' => $mode, 'autorename' => $autorename, 'mute' => true ) ),
				'Content-Type'    => 'application/octet-stream',
			),
			$bytes,
			300
		);
		return Http::json( $response['body'] );
	}

	/**
	 * What is in a folder.
	 *
	 * Reading is not what this client was written for - it was written to put
	 * backups somewhere - but a store you can only write to is a store nobody
	 * can check. Listing, searching and handing out a short-lived link are the
	 * plainest reads Dropbox has, and they share the token handling that is
	 * already here rather than growing a second copy of it somewhere else.
	 *
	 * @return array<string,mixed> Dropbox' own answer: entries, cursor, has_more.
	 */
	/**
	 * Walk a folder, handing each entry to a callback.
	 *
	 * listFolder() collects what it finds, which is the right shape for showing
	 * somebody a folder and the wrong one for counting a whole archive: a few
	 * thousand entries would be held in memory only to be thrown away. This
	 * streams them instead, so a question about ten thousand files can be
	 * answered with one number.
	 *
	 * @param callable(array<string,mixed>):void $each
	 * @return bool True if the folder ran out, false if it stopped at maxPages.
	 */
	public function walk( string $path, callable $each, bool $recursive = true, int $maxPages = 60 ): bool {
		$body = Http::json(
			$this->call(
				'https://api.dropboxapi.com/2/files/list_folder',
				array( 'Content-Type' => 'application/json' ),
				(string) wp_json_encode(
					array(
						'path'      => '/' === $path ? '' : rtrim( $path, '/' ),
						'recursive' => $recursive,
						'limit'     => 2000,
					)
				),
				30
			)['body']
		);

		$pages = 0;
		while ( true ) {
			foreach ( (array) ( $body['entries'] ?? array() ) as $entry ) {
				if ( is_array( $entry ) ) {
					$each( $entry );
				}
			}
			if ( empty( $body['has_more'] ) ) {
				return true;
			}
			if ( ++$pages >= $maxPages ) {
				return false;
			}
			$body = Http::json(
				$this->call(
					'https://api.dropboxapi.com/2/files/list_folder/continue',
					array( 'Content-Type' => 'application/json' ),
					(string) wp_json_encode( array( 'cursor' => (string) ( $body['cursor'] ?? '' ) ) ),
					30
				)['body']
			);
		}
	}

	/**
	 * What is in a folder, all of it.
	 *
	 * Dropbox answers a page at a time and treats the limit as a suggestion,
	 * so a single request is not the folder - it is whatever fitted. Worse, the
	 * order is Dropbox' own: a folder of fifteen entries can come back holding
	 * only the contents of the first subfolder, and the caller has no way of
	 * telling that from a folder that really does hold only that. So the pages
	 * are followed until the folder runs out, the caller's limit is reached, or
	 * ten rounds have passed - whichever comes first.
	 *
	 * @return array{entries:array<int,mixed>,has_more:bool}
	 */
	public function listFolder( string $path, bool $recursive = false, int $limit = 200 ): array {
		$wanted = max( 1, min( 2000, $limit ) );
		$body   = Http::json(
			$this->call(
				'https://api.dropboxapi.com/2/files/list_folder',
				array( 'Content-Type' => 'application/json' ),
				(string) wp_json_encode(
					array(
						'path'      => '/' === $path ? '' : rtrim( $path, '/' ),
						'recursive' => $recursive,
						'limit'     => $wanted,
					)
				),
				30
			)['body']
		);

		$entries = is_array( $body['entries'] ?? null ) ? $body['entries'] : array();
		$pages   = 0;
		while ( ! empty( $body['has_more'] ) && count( $entries ) < $wanted && $pages < 10 ) {
			++$pages;
			$body = Http::json(
				$this->call(
					'https://api.dropboxapi.com/2/files/list_folder/continue',
					array( 'Content-Type' => 'application/json' ),
					(string) wp_json_encode( array( 'cursor' => (string) ( $body['cursor'] ?? '' ) ) ),
					30
				)['body']
			);
			if ( is_array( $body['entries'] ?? null ) ) {
				$entries = array_merge( $entries, $body['entries'] );
			}
		}

		return array(
			'entries'  => array_slice( $entries, 0, $wanted ),
			'has_more' => ! empty( $body['has_more'] ) || count( $entries ) > $wanted,
		);
	}

	/** @return array<string,mixed> */
	public function search( string $query, string $path = '', int $limit = 50 ): array {
		$options = array( 'max_results' => max( 1, min( 1000, $limit ) ), 'file_status' => 'active' );
		if ( '' !== trim( $path ) && '/' !== $path ) {
			$options['path'] = rtrim( $path, '/' );
		}
		$response = $this->call(
			'https://api.dropboxapi.com/2/files/search_v2',
			array( 'Content-Type' => 'application/json' ),
			(string) wp_json_encode( array( 'query' => $query, 'options' => $options ) ),
			30
		);
		return Http::json( $response['body'] );
	}

	/**
	 * A link to one file that Dropbox stops honouring after four hours.
	 *
	 * Short-lived on purpose: it is a way to open a document now, not a way to
	 * publish one. It grants whoever holds it read access for those hours, so
	 * it belongs in the same category as sending the file itself.
	 */
	public function temporaryLink( string $path ): array {
		$response = $this->call(
			'https://api.dropboxapi.com/2/files/get_temporary_link',
			array( 'Content-Type' => 'application/json' ),
			(string) wp_json_encode( array( 'path' => $path ) ),
			30
		);
		return Http::json( $response['body'] );
	}

	/**
	 * Make a folder, and say so plainly if it is already there.
	 *
	 * Dropbox answers 409 conflict/folder when the path exists. That is not an
	 * error worth throwing: the caller wanted a folder at that path and there is
	 * one, so it is told which, and nothing is overwritten either way.
	 *
	 * @return array{path:string,created:bool}
	 */
	public function createFolder( string $path ): array {
		$path = '/' . trim( str_replace( '\\', '/', $path ), '/' );
		try {
			$response = $this->call(
				'https://api.dropboxapi.com/2/files/create_folder_v2',
				array( 'Content-Type' => 'application/json' ),
				(string) wp_json_encode( array( 'path' => $path, 'autorename' => false ) ),
				30
			);
		} catch ( RuntimeException $e ) {
			if ( str_contains( $e->getMessage(), 'conflict' ) ) {
				return array( 'path' => $path, 'created' => false );
			}
			throw $e;
		}
		$body = Http::json( $response['body'] );

		return array(
			'path'    => (string) ( $body['metadata']['path_display'] ?? $path ),
			'created' => true,
		);
	}

	/**
	 * Move or rename, without ever landing on top of something.
	 *
	 * autorename is on by default and that is the whole point: a move that
	 * silently replaces a file at the destination is a deletion wearing
	 * another name. "tilbud (1).docx" is a smaller problem than a tilbud that
	 * is gone.
	 *
	 * @return array{path:string,name:string}
	 */
	public function move( string $from, string $to, bool $autorename = true ): array {
		$response = $this->call(
			'https://api.dropboxapi.com/2/files/move_v2',
			array( 'Content-Type' => 'application/json' ),
			(string) wp_json_encode(
				array(
					'from_path'  => $from,
					'to_path'    => $to,
					'autorename' => $autorename,
				)
			),
			60
		);
		$body = Http::json( $response['body'] );

		return array(
			'path' => (string) ( $body['metadata']['path_display'] ?? $to ),
			'name' => (string) ( $body['metadata']['name'] ?? wp_basename( $to ) ),
		);
	}

	/** Copy, with the same refusal to overwrite. @return array{path:string,name:string} */
	public function copy( string $from, string $to, bool $autorename = true ): array {
		$response = $this->call(
			'https://api.dropboxapi.com/2/files/copy_v2',
			array( 'Content-Type' => 'application/json' ),
			(string) wp_json_encode(
				array(
					'from_path'  => $from,
					'to_path'    => $to,
					'autorename' => $autorename,
				)
			),
			60
		);
		$body = Http::json( $response['body'] );

		return array(
			'path' => (string) ( $body['metadata']['path_display'] ?? $to ),
			'name' => (string) ( $body['metadata']['name'] ?? wp_basename( $to ) ),
		);
	}

	/**
	 * The bytes of a file.
	 *
	 * Goes through a temporary link rather than the download endpoint, so the
	 * body arrives as an ordinary HTTP response that wp_remote_get can hold,
	 * without the argument-in-a-header dance the content API otherwise wants.
	 */
	public function download( string $path, int $maxBytes = 100 * 1024 * 1024 ): string {
		$link = (string) ( $this->temporaryLink( $path )['link'] ?? '' );
		if ( '' === $link ) {
			throw new RuntimeException( 'Dropbox gave no link for ' . esc_html( $path ) . '.' );
		}

		$response = wp_remote_get( $link, array( 'timeout' => 120 ) );
		if ( is_wp_error( $response ) ) {
			throw new RuntimeException( 'Could not read ' . esc_html( $path ) . ': ' . esc_html( $response->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code > 299 ) {
			throw new RuntimeException( 'Dropbox answered ' . esc_html( (string) $code ) . ' for ' . esc_html( $path ) . '.' );
		}

		$bytes = (string) wp_remote_retrieve_body( $response );
		if ( strlen( $bytes ) > $maxBytes ) {
			throw new RuntimeException( 'That file is larger than this may hold.' );
		}

		return $bytes;
	}

	/**
	 * The PDF Dropbox makes of a document.
	 *
	 * Word documents are not sent to customers - a .docx is a file the
	 * recipient can edit, reflow in their own fonts, or fail to open at all.
	 * Converting one needs an office suite, which a WordPress host does not
	 * have, and a conversion service, which costs money. Dropbox already has
	 * both: it renders a PDF preview of every document it stores, and handing
	 * it back is one call on the connection that is here anyway.
	 *
	 * The PDF is Dropbox' own rendering of the file as it stands, so the
	 * letterhead, the logo, the footer and the page breaks are the ones in the
	 * document. Nothing is laid out a second time, and nothing can drift
	 * between what was approved and what was sent.
	 *
	 * Only documents can be previewed: .doc, .docx, .rtf, .odt, .pptx and a
	 * few more. Anything else comes back as a refusal from Dropbox rather than
	 * as an empty file.
	 */
	public function preview( string $path, int $maxBytes = 25 * 1024 * 1024 ): string {
		$response = $this->call(
			'https://content.dropboxapi.com/2/files/get_preview',
			array( 'Dropbox-API-Arg' => (string) wp_json_encode( array( 'path' => $path ) ) ),
			'',
			120
		);

		$bytes = (string) $response['body'];
		if ( '' === $bytes ) {
			throw new RuntimeException( 'Dropbox returned an empty preview for ' . esc_html( $path ) . '.' );
		}
		if ( strlen( $bytes ) > $maxBytes ) {
			throw new RuntimeException( 'That preview is larger than this may hold.' );
		}
		if ( ! str_starts_with( $bytes, '%PDF' ) ) {
			throw new RuntimeException( 'Dropbox did not answer with a PDF for ' . esc_html( $path ) . '.' );
		}

		return $bytes;
	}

	public function delete( string $path ): void {
		$this->call(
			'https://api.dropboxapi.com/2/files/delete_v2',
			array( 'Content-Type' => 'application/json' ),
			(string) wp_json_encode( array( 'path' => $path ) ),
			30
		);
	}

	/** @return array<string,mixed> */
	private function uploadInSession( string $path, string $bytes, string $mode = 'overwrite', bool $autorename = false ): array {
		$total  = strlen( $bytes );
		$start  = $this->call(
			'https://content.dropboxapi.com/2/files/upload_session/start',
			array( 'Dropbox-API-Arg' => '{"close":false}', 'Content-Type' => 'application/octet-stream' ),
			substr( $bytes, 0, self::CHUNK ),
			300
		);
		$session = (string) ( Http::json( $start['body'] )['session_id'] ?? '' );
		if ( '' === $session ) {
			throw new RuntimeException( 'Dropbox did not open an upload session.' );
		}
		$offset = min( self::CHUNK, $total );
		while ( $total - $offset > self::CHUNK ) {
			$this->call(
				'https://content.dropboxapi.com/2/files/upload_session/append_v2',
				array(
					'Dropbox-API-Arg' => (string) wp_json_encode( array( 'cursor' => array( 'session_id' => $session, 'offset' => $offset ), 'close' => false ) ),
					'Content-Type'    => 'application/octet-stream',
				),
				substr( $bytes, $offset, self::CHUNK ),
				300
			);
			$offset += self::CHUNK;
		}
		$finish = $this->call(
			'https://content.dropboxapi.com/2/files/upload_session/finish',
			array(
				'Dropbox-API-Arg' => (string) wp_json_encode(
					array(
						'cursor' => array( 'session_id' => $session, 'offset' => $offset ),
						'commit' => array( 'path' => $path, 'mode' => $mode, 'autorename' => $autorename, 'mute' => true ),
					)
				),
				'Content-Type'    => 'application/octet-stream',
			),
			(string) substr( $bytes, $offset ),
			300
		);
		return Http::json( $finish['body'] );
	}

	/**
	 * One authorised request, retried once with a fresh token if the cached one
	 * has stopped working early (rotated secret, withdrawn access).
	 *
	 * @param array<string,string> $headers
	 * @return array{code:int,body:string,headers:array<string,string>}
	 */
	private function call( string $url, array $headers, string $body, int $timeout ): array {
		$config   = $this->connections->get();
		$send     = fn(): array => Http::request( 'POST', $url, array( 'timeout' => $timeout, 'headers' => array( 'Authorization' => 'Bearer ' . $this->accessToken( $config ) ) + $headers, 'body' => $body ) );
		$response = $send();
		if ( 401 === $response['code'] && $this->canRefresh( $config ) ) {
			$this->connections->forgetAccessToken( 'dropbox' );
			$response = $send();
		}
		if ( ! Http::ok( $response ) ) {
			throw new RuntimeException( esc_html( $this->explain( $response['code'], $response['body'] ) ) );
		}
		return $response;
	}

	/** @param array<string,string> $config */
	private function accessToken( array $config ): string {
		if ( ! $this->canRefresh( $config ) ) {
			$pasted = trim( $config['dropbox_token'] );
			if ( '' === $pasted ) {
				throw new RuntimeException( 'Dropbox is not connected. Add the app key, app secret and refresh token first.' );
			}
			return $pasted;
		}
		$cached = $this->connections->cachedAccessToken( 'dropbox' );
		if ( '' !== $cached ) {
			return $cached;
		}
		$response = Http::request(
			'POST',
			'https://api.dropboxapi.com/oauth2/token',
			array(
				'timeout' => 30,
				'headers' => array(
					'Authorization' => 'Basic ' . base64_encode( $config['dropbox_app_key'] . ':' . $config['dropbox_app_secret'] ),
					'Content-Type'  => 'application/x-www-form-urlencoded',
				),
				'body'    => http_build_query( array( 'grant_type' => 'refresh_token', 'refresh_token' => trim( $config['dropbox_refresh_token'] ) ), '', '&' ),
			)
		);
		if ( 200 !== $response['code'] ) {
			throw new RuntimeException( esc_html( 'Dropbox refused to renew the connection: ' . $this->refusal( $response['body'] ) ) );
		}
		$body  = Http::json( $response['body'] );
		$token = trim( (string) ( $body['access_token'] ?? '' ) );
		if ( '' === $token ) {
			throw new RuntimeException( 'Dropbox renewed the connection but returned no access token.' );
		}
		// Two minutes short of what Dropbox promises, so an upload that starts at the edge finishes inside it.
		$this->connections->cacheAccessToken( $token, (int) ( $body['expires_in'] ?? 14400 ) - 120, 'dropbox' );
		return $token;
	}

	/** invalid_client is the app key or secret; invalid_grant is the refresh token. */
	private function refusal( string $body ): string {
		$code = (string) ( Http::json( $body )['error'] ?? '' );
		if ( 'invalid_client' === $code ) {
			return 'the app key or the app secret is not accepted (invalid_client).';
		}
		if ( 'invalid_grant' === $code ) {
			return 'the refresh token is not accepted (invalid_grant). It may be an authorization code rather than a refresh token, or it was issued without token_access_type=offline.';
		}
		return Http::reason( $body );
	}

	/** @param array<string,string> $config */
	private function canRefresh( array $config ): bool {
		return '' !== trim( $config['dropbox_app_key'] ) && '' !== trim( $config['dropbox_app_secret'] ) && '' !== trim( $config['dropbox_refresh_token'] );
	}

	private function explain( int $code, string $body ): string {
		return match ( $code ) {
			401     => 'Dropbox rejected the connection. The access has expired or been withdrawn - renew it.',
			403     => 'Dropbox refused access to that folder. The app is missing a permission: files.content.write to upload, files.metadata.read to list or search, files.content.read to open a file. Note that granting one does not change a refresh token that was issued earlier - a new one has to be made after Submit.',
			409     => 'Dropbox refused the path: ' . Http::reason( $body ),
			429     => 'Dropbox is rate limiting uploads. Try again in a few minutes.',
			default => 'Dropbox rejected the request (HTTP ' . $code . '): ' . Http::reason( $body ),
		};
	}
}
