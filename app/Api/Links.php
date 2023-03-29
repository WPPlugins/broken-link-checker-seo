<?php
namespace AIOSEO\BrokenLinkChecker\Api;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use AIOSEO\BrokenLinkChecker\Models;

/**
 * Handles link related routes.
 *
 * @since 1.0.0
 */
class Links {
	/**
	 * Returns the data for the Broken Links Report.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request  $request The REST Request
	 * @return \WP_REST_Response          The response.
	 */
	public static function fetchData( $request ) {
		$body       = $request->get_json_params();
		$limit      = ! empty( $body['limit'] ) ? intval( $body['limit'] ) : 20;
		$offset     = ! empty( $body['offset'] ) ? intval( $body['offset'] ) : 0;
		$searchTerm = ! empty( $body['searchTerm'] ) ? sanitize_text_field( $body['searchTerm'] ) : null;
		$filter     = ! empty( $body['filter'] ) ? sanitize_text_field( $body['filter'] ) : 'all';

		return new \WP_REST_Response( [
			'success' => true,
			'links'   => aioseoBrokenLinkChecker()->helpers->getLinksData( $limit, $offset, $searchTerm, $filter )
		], 200 );
	}

	/**
	 * Deletes the given post.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request  $request The REST Request
	 * @return \WP_REST_Response          The response.
	 */
	public static function deletePost( $request ) {
		$body   = $request->get_json_params();
		$postId = ! empty( $body['postId'] ) ? intval( $body['postId'] ) : null;
		if ( empty( $postId ) ) {
			return new \WP_REST_Response( [
				'success' => false,
				'message' => 'No post ID given.'
			], 400 );
		}

		$success = wp_trash_post( $postId );
		if ( empty( $success ) ) {
			return new \WP_REST_Response( [
				'success' => false,
				'message' => 'The post could not be trashed.'
			], 400 );
		}

		Models\Link::deleteLinks( $postId );

		return new \WP_REST_Response( [
			'success' => true
		], 200 );
	}

	/**
	 * Executes the given bulk action on the given rows.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request  $request The REST Request
	 * @return \WP_REST_Response          The response.
	 */
	public static function bulk( $request ) {
		$body         = $request->get_json_params();
		$action = ! empty( $body['action'] ) ? sanitize_text_field( $body['action'] ) : null;
		$rows   = ! empty( $body['rows'] ) ? $body['rows'] : null;
		if ( empty( $action ) || empty( $rows ) ) {
			return new \WP_REST_Response( [
				'success' => false,
				'message' => 'No action or rows given.'
			], 400 );
		}

		switch ( $action ) {
			case 'recheck':
				$response = null;
				foreach ( $rows as $row ) {
					$response = self::recheckLink( $row['linkStatusId'] );
				}

				if ( null !== $response ) {
					aioseoBrokenLinkChecker()->internalOptions->internal->license->quotaRemaining = $response->quotaRemaining;
					if ( aioseoBrokenLinkChecker()->internalOptions->internal->license->quota !== $response->quota ) {
						// If the quota changed, reactivate the license to pull in the latest date from the marketing site.
						aioseoBrokenLinkChecker()->internalOptions->internal->license->quota = $response->quota;
						aioseoBrokenLinkChecker()->license->activate();
					}
				}
				break;
			case 'dismiss':
				foreach ( $rows as $row ) {
					self::setLinkDismissed( $row['linkStatusId'] );
				}
				break;
			case 'undismiss':
				foreach ( $rows as $row ) {
					self::setLinkDismissed( $row['linkStatusId'], false );
				}
				break;
			case 'unlink':
				foreach ( $rows as $row ) {
					self::unlinkLink( $row['linkId'] );
				}
				break;
			default:
				break;
		}

		return new \WP_REST_Response( [
			'success' => true
		], 200 );
	}

	/**
	 * Dismisses the given link.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request  $request The REST Request
	 * @return \WP_REST_Response          The response.
	 */
	public static function dismiss( $request ) {
		$body         = $request->get_json_params();
		$linkStatusId = ! empty( $body['linkStatusId'] ) ? intval( $body['linkStatusId'] ) : null;
		if ( empty( $linkStatusId ) ) {
			return new \WP_REST_Response( [
				'success' => false,
				'message' => 'No link status ID given.'
			], 400 );
		}

		$success = self::setLinkDismissed( $linkStatusId );
		if ( ! $success ) {
			return new \WP_REST_Response( [
				'success' => false,
				'message' => 'No link status found.'
			], 400 );
		}

		return new \WP_REST_Response( [
			'success' => true
		], 200 );
	}

	/**
	 * Undismisses the given link.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request  $request The REST Request
	 * @return \WP_REST_Response          The response.
	 */
	public static function undismiss( $request ) {
		$body         = $request->get_json_params();
		$linkStatusId = ! empty( $body['linkStatusId'] ) ? intval( $body['linkStatusId'] ) : null;
		if ( empty( $linkStatusId ) ) {
			return new \WP_REST_Response( [
				'success' => false,
				'message' => 'No link status ID given.'
			], 400 );
		}

		$success = self::setLinkDismissed( $linkStatusId, false );
		if ( ! $success ) {
			return new \WP_REST_Response( [
				'success' => false,
				'message' => 'No link status found.'
			], 400 );
		}

		return new \WP_REST_Response( [
			'success' => true
		], 200 );
	}

	/**
	 * Sets the dismissed value for a given Link Status object.
	 *
	 * @since 1.0.0
	 *
	 * @param  int  $linkStatusId The Link Status ID.
	 * @param  bool $value        The new value.
	 * @return bool               Whether the record was updated.
	 */
	private static function setLinkDismissed( $linkStatusId, $value = true ) {
		$linkStatus = Models\LinkStatus::getById( $linkStatusId );
		if ( ! $linkStatus->exists() ) {
			return false;
		}

		$linkStatus->dismissed = $value;
		$linkStatus->save();

		return true;
	}

	/**
	 * Unlinks the given link.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request  $request The REST Request
	 * @return \WP_REST_Response          The response.
	 */
	public static function unlink( $request ) {
		$body   = $request->get_json_params();
		$linkId = ! empty( $body['linkId'] ) ? intval( $body['linkId'] ) : null;
		if ( empty( $linkId ) ) {
			return new \WP_REST_Response( [
				'success' => false,
				'message' => 'No link ID given.'
			], 400 );
		}

		$success = self::unlinkLink( $linkId );
		if ( empty( $success ) ) {
			return new \WP_REST_Response( [
				'success' => false,
				'message' => 'Link could not be removed.'
			], 400 );
		}

		return new \WP_REST_Response( [
			'success' => true
		], 200 );
	}

	/**
	 * Unlinks a given link.
	 *
	 * @since 1.0.0
	 *
	 * @param  int  $linkId The Link ID.
	 * @return bool         Whether the Link was unlinked.
	 */
	private static function unlinkLink( $linkId ) {
		$link = Models\Link::getById( $linkId );
		if ( ! $link->exists() ) {
			return false;
		}

		$post = get_post( $link->post_id );
		if ( ! is_a( $post, 'WP_Post' ) ) {
			return false;
		}

		// First, remove the link in the phrase.
		$anchor        = $link->anchor;
		$newPhraseHtml = preg_replace( "/<a.*?>(${anchor})<\/a>/", '$1', $link->phrase_html );

		// Then, replace the phrase in the post content.
		$postContent   = preg_replace( '/&nbsp;/', ' ', $post->post_content );
		$oldPhraseHtml = aioseoBrokenLinkChecker()->helpers->escapeRegex( $link->phrase_html );
		$pattern       = "/$oldPhraseHtml/i";

		$postContent = preg_replace( $pattern, $newPhraseHtml, $postContent );

		// Confirm that the old phrase is no longer there.
		if ( preg_match( $pattern, $postContent ) ) {
			return false;
		}

		// Now, update the post with the modified post content.
		$error = wp_update_post( [
			'ID'           => $link->post_id,
			'post_content' => $postContent
		], true );

		if ( 0 === $error || is_a( $error, 'WP_Error' ) ) {
			return false;
		}

		$link->delete();

		return true;
	}

	/**
	 * Updates the given link.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request  $request The REST Request
	 * @return \WP_REST_Response          The response.
	 */
	public static function update( $request ) {
		$body      = $request->get_json_params();
		$linkId    = ! empty( $body['linkId'] ) ? intval( $body['linkId'] ) : null;
		$newAnchor = ! empty( $body['newAnchor'] ) ? sanitize_text_field( $body['newAnchor'] ) : null;
		$newUrl    = ! empty( $body['newUrl'] ) ? sanitize_text_field( $body['newUrl'] ) : null;
		if ( empty( $linkId ) || empty( $newAnchor ) || empty( $newUrl ) ) {
			return new \WP_REST_Response( [
				'success' => false,
				'message' => 'No link ID, anchor or URL given.'
			], 400 );
		}

		$success = self::updateLink( $linkId, $newAnchor, $newUrl );
		if ( empty( $success ) ) {
			return new \WP_REST_Response( [
				'success' => false,
				'message' => 'Link could not be updated.'
			], 400 );
		}

		return new \WP_REST_Response( [
			'success' => true
		], 200 );
	}

	/**
	 * Updates a given link with a new anchor and/or URL.
	 *
	 * @since 1.0.0
	 *
	 * @param  int    $linkId    The Link ID.
	 * @param  string $newAnchor The new anchor.
	 * @param  string $newUrl    The new URL.
	 * @return bool              Whether the Link was updated.
	 */
	private static function updateLink( $linkId, $newAnchor, $newUrl ) {
		$link = Models\Link::getById( $linkId );
		if ( ! $link->exists() ) {
			return false;
		}

		$post = get_post( $link->post_id );
		if ( ! is_a( $post, 'WP_Post' ) ) {
			return false;
		}

		// First, update the link in the phrase.
		$oldAnchor     = aioseoBrokenLinkChecker()->helpers->escapeRegex( $link->anchor );
		$oldUrl        = aioseoBrokenLinkChecker()->helpers->escapeRegex( $link->url );
		$escapedAnchor = aioseoBrokenLinkChecker()->helpers->escapeRegexReplacement( $newAnchor );
		$escapedUrl    = aioseoBrokenLinkChecker()->helpers->escapeRegexReplacement( $newUrl );

		$newPhraseHtml = preg_replace( "/(<a.*?href=\")(${oldUrl})(\".*?>)(${oldAnchor})(<\/a>)/i", "$1${escapedUrl}$3${escapedAnchor}$5", $link->phrase_html );

		// Then, replace the phrase in the post content.
		$postContent   = preg_replace( '/&nbsp;/', ' ', $post->post_content );
		$oldPhraseHtml = aioseoBrokenLinkChecker()->helpers->escapeRegex( $link->phrase_html );
		$pattern       = "/$oldPhraseHtml/i";

		$postContent = preg_replace( $pattern, $newPhraseHtml, $postContent );

		// Confirm that the old phrase is no longer there.
		if ( preg_match( $pattern, $postContent ) ) {
			return false;
		}

		$limitModifiedDate = aioseoBrokenLinkChecker()->options->general->linkTweaks->limitModifiedDate;
		$date              = $limitModifiedDate ? $post->post_modified : date( 'Y-m-d H:i:s' );
		$gmDate            = $limitModifiedDate ? $post->post_modified_gmt : gmdate( 'Y-m-d H:i:s' );

		// Now, update the post with the modified post content.
		$error = wp_update_post( [
			'ID'                 => $link->post_id,
			'post_content'       => $postContent,
			'post_modified'      => $date,
			'post_modified_date' => $gmDate
		], true );

		if ( 0 === $error || is_a( $error, 'WP_Error' ) ) {
			return false;
		}

		$linkStatus = Models\LinkStatus::getByUrl( $newUrl );
		if ( ! $linkStatus->exists() ) {
			$linkStatusId = aioseoBrokenLinkChecker()->core->db->insert( 'aioseo_blc_link_status' )
				->set( [
					'url'      => $newUrl,
					'url_hash' => sha1( $newUrl ),
					'created'  => aioseoBrokenLinkChecker()->helpers->timeToMysql( time() ),
					'updated'  => aioseoBrokenLinkChecker()->helpers->timeToMysql( time() )
				] )
				->run()
				->insertId();

			if ( $linkStatusId ) {
				$link->blc_link_status_id = $linkStatusId;
			}
		}

		// The "save_post" callback will trigger a rescan of the post, so we can delete the existing Link record.
		$link->delete();

		return true;
	}

	/**
	 * Rechecks the given link.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request  $request The REST Request
	 * @return \WP_REST_Response          The response.
	 */
	public static function recheck( $request ) {
		$body         = $request->get_json_params();
		$linkStatusId = ! empty( $body['linkStatusId'] ) ? intval( $body['linkStatusId'] ) : null;
		if ( empty( $linkStatusId ) ) {
			return new \WP_REST_Response( [
				'success' => false,
				'message' => 'No link status ID given.'
			], 400 );
		}

		$response = self::recheckLink( $linkStatusId );
		if ( ! $response ) {
			return new \WP_REST_Response( [
				'success' => false,
				'message' => 'Link could not be checked.'
			], 400 );
		}

		aioseoBrokenLinkChecker()->internalOptions->internal->license->quotaRemaining = $response->quotaRemaining;
		if ( aioseoBrokenLinkChecker()->internalOptions->internal->license->quota !== $response->quota ) {
			// If the quota changed, reactivate the license to pull in the latest date from the marketing site.
			aioseoBrokenLinkChecker()->internalOptions->internal->license->quota = $response->quota;
			aioseoBrokenLinkChecker()->license->activate();
		}

		return new \WP_REST_Response( [
			'success' => true
		], 200 );
	}

	/**
	 * Rechecks a given link.
	 *
	 * @since 1.0.0
	 *
	 * @param  int         $linkStatusId The Link Status ID.
	 * @return object|bool               The response or false if the link could not be checked.
	 */
	private static function recheckLink( $linkStatusId ) {
		$linkStatus = Models\LinkStatus::getById( $linkStatusId );
		if ( ! $linkStatus->exists() ) {
			return false;
		}

		$requestBody = array_merge(
			aioseoBrokenLinkChecker()->main->linkStatus->data->getBaseData(),
			[ 'url' => $linkStatus->url ]
		);

		$response     = aioseoBrokenLinkChecker()->main->linkStatus->doPostRequest( 'recheck', $requestBody );
		$responseCode = (int) wp_remote_retrieve_response_code( $response );
		$responseBody = json_decode( wp_remote_retrieve_body( $response ) );
		if ( is_wp_error( $response ) && 200 !== $responseCode || empty( $responseBody->success ) || empty( $responseBody->url ) ) {
			return false;
		}

		aioseoBrokenLinkChecker()->main->linkStatus->parseResultsHelper( $responseBody->url );

		return $responseBody;
	}

	/**
	 * Returns the scan percent completed.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request $request The request
	 * @return \WP_Response              The response.
	 */
	public static function getScanPercent( $request ) {
		$body   = $request->get_json_params();
		$scan = ! empty( $body['scan'] ) ? sanitize_text_field( $body['scan'] ) : '';
		if ( empty( $scan ) ) {
			return new \WP_REST_Response( [
				'success' => false,
				'message' => 'No scan name given.'
			], 400 );
		}

		$percentage = 0;
		switch ( $scan ) {
			case 'links':
				$percentage = aioseoBrokenLinkChecker()->main->links->data->getScanPercentage();
				break;
			default:
				break;
		}

		return new \WP_REST_Response( [
			'success' => true,
			'percent' => $percentage
		], 200 );
	}

}