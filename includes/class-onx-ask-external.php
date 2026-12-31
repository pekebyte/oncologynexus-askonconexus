<?php
/** Retrieve evidence from external providers for the shared answer prompt. */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class OncologyNexus_Ask_External {
	private $settings;
	private $llm;

	public function __construct( OncologyNexus_Ask_Settings $settings, OncologyNexus_Ask_LLM $llm ) {
		$this->settings = $settings;
		$this->llm = $llm;
	}

	public static function normalize_domains( $value ) {
		$domains = preg_split( '/[\s,]+/', strtolower( (string) $value ), -1, PREG_SPLIT_NO_EMPTY );
		return array_values( array_unique( array_filter( array_map( static function ( $domain ) {
			return rtrim( $domain, '.' );
		}, $domains ), static function ( $domain ) {
			return (bool) preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $domain );
		} ) ) );
	}

	private function blocked( $host ) {
		$host = rtrim( strtolower( (string) $host ), '.' );
		foreach ( self::normalize_domains( $this->settings->get( 'web_search_blocklist', '' ) ) as $domain ) {
			if ( $host === $domain || substr( $host, -strlen( '.' . $domain ) ) === '.' . $domain ) {
				return true;
			}
		}
		return false;
	}

	public function domains() {
		return array_values( array_filter( array( 'cancer.gov', 'fda.gov', 'ema.europa.eu', 'clinicaltrials.gov', 'pubmed.ncbi.nlm.nih.gov' ), function ( $domain ) {
			return ! $this->blocked( $domain );
		} ) );
	}

	public function requests( $question ) {
		$requests = array();
		$grok = $this->llm->web_evidence_request( $question, $this->domains() );
		if ( $grok && ! $this->blocked( 'api.x.ai' ) ) {
			$requests['grok'] = $grok;
		}

		$subject = OncologyNexus_Ask_LLM::publication_subject( $question ) ?: OncologyNexus_Ask_LLM::definition_subject( $question );
		if ( '' === $subject ) {
			$subject = preg_replace( '/^\s*(?:what (?:is|are) (?:the )?|tell me about |explain )?(?:(?:latest|recent|new) (?:advances|updates|research|developments|news) (?:in|on|about) )?/iu', '', $question );
		}
		$terms = trim( preg_replace( '/[^\p{L}\p{N}\s-]+/u', ' ', $subject ) );
		if ( '' === $terms ) {
			return $requests;
		}
		if ( ! $this->blocked( 'www.ebi.ac.uk' ) && ! $this->blocked( 'pubmed.ncbi.nlm.nih.gov' ) ) {
			$terms_for_pmc = preg_replace( '/\b(?:AND|OR|NOT)\b/u', ' ', $terms );
			if ( preg_match( '/[\p{L}\p{N}]/u', $terms_for_pmc ) ) {
				$query = '(' . trim( $terms_for_pmc ) . ') AND SRC:MED AND HAS_ABSTRACT:Y';
				if ( preg_match( '/\b(?:latest|newest|recent|[uú]ltim[oa]s?|reciente[s]?)\b/iu', $question ) ) {
					$query .= ' AND FIRST_PDATE:[' . gmdate( 'Y-m-d', strtotime( '-2 years' ) ) . ' TO ' . gmdate( 'Y-m-d' ) . ']';
				}
				$requests['publications'] = array(
					'url' => 'https://www.ebi.ac.uk/europepmc/webservices/rest/search?' . http_build_query( array(
						'query' => $query,
						'resultType' => 'core', 'format' => 'json', 'pageSize' => 4,
					), '', '&', PHP_QUERY_RFC3986 ),
					'timeout' => 6,
				);
			}
		}
		if ( ! $this->blocked( 'clinicaltrials.gov' ) && preg_match( '/\b(?:NCT\d{8}|[a-z]{3,}-\d{2,}|trials?|phase|ensayos?)\b/iu', $question, $match ) ) {
			$query = preg_match( '/^(?:NCT\d{8}|[a-z]{3,}-\d{2,})$/i', $match[0] ) ? $match[0] : $terms;
			$requests['registry'] = array(
				'url' => 'https://clinicaltrials.gov/api/v2/studies?' . http_build_query( array( 'query.term' => $query, 'pageSize' => 3 ), '', '&', PHP_QUERY_RFC3986 ),
				'timeout' => 6,
			);
		}
		return $requests;
	}

	public function evidence( array $results, $question ) {
		$sources = array();
		$errors = array();
		// Prefer a registry or journal record to a search summary of the same URL.
		foreach ( array( 'registry', 'publications', 'grok' ) as $provider ) {
			if ( ! isset( $results[ $provider ] ) ) {
				continue;
			}
			$data = $results[ $provider ];
			if ( 'grok' === $provider && ! is_wp_error( $data ) ) {
				$data = $this->llm->web_evidence( $data, $this->domains() );
			}
			if ( is_wp_error( $data ) ) {
				$errors[ $provider ] = array_merge( array( 'code' => $data->get_error_code() ), array_intersect_key( (array) $data->get_error_data(), array_flip( array( 'status', 'transport_code', 'elapsed_ms', 'timeout_s', 'curl_errno' ) ) ) );
				continue;
			}
			$rows = 'publications' === $provider ? $this->papers( $data ) : ( 'registry' === $provider ? $this->trials( $data ) : $data );
			foreach ( $rows as $source ) {
				$url = untrailingslashit( $source['url'] );
				if ( ! $this->blocked( wp_parse_url( $url, PHP_URL_HOST ) ) && ! isset( $sources[ $url ] ) ) {
					$sources[ $url ] = $source;
				}
			}
		}

		// Preserve the previously vetted NCI reference as evidence for definitions.
		if ( ! $this->blocked( 'www.cancer.gov' ) && preg_match( '/^(?:ras mutations?|(?:mutaci[oó]n|mutaciones) (?:(?:en|de|del) (?:el )?(?:gen )?)?ras)$/iu', OncologyNexus_Ask_LLM::definition_subject( $question ) ) ) {
			$url = preg_match( '/^[¿¡]|\bmutaci[oó]n\b|\bmutaciones\b/iu', $question )
				? 'https://www.cancer.gov/espanol/publicaciones/diccionarios/diccionario-cancer/def/familia-del-gen-ras'
				: 'https://www.cancer.gov/publications/dictionaries/cancer-terms/def/ras-gene-family';
			$sources = array( untrailingslashit( $url ) => $this->source( $url, 'NCI Dictionary of Cancer Terms – RAS gene family', 'web page', 'KRAS, NRAS and HRAS are RAS-family genes. They encode proteins involved in cell growth signaling. Mutated forms of these genes occur in some cancers.', '', 'National Cancer Institute' ) ) + $sources;
		}

		return array( 'sources' => array_values( $sources ), 'errors' => $errors );
	}

	private function papers( array $data ) {
		$out = array();
		foreach ( (array) ( $data['resultList']['result'] ?? array() ) as $paper ) {
			$id = (string) ( $paper['pmid'] ?? '' );
			$abstract = wp_strip_all_tags( $paper['abstractText'] ?? '' );
			if ( ctype_digit( $id ) && ! empty( $paper['title'] ) && '' !== $abstract ) {
				$out[] = $this->source( 'https://pubmed.ncbi.nlm.nih.gov/' . $id . '/', $paper['title'], 'journal article', $abstract, $paper['firstPublicationDate'] ?? '', $paper['authorString'] ?? '' );
			}
		}
		return $out;
	}

	private function trials( array $data ) {
		$out = array();
		foreach ( (array) ( $data['studies'] ?? array() ) as $study ) {
			$protocol = $study['protocolSection'] ?? array();
			$id = $protocol['identificationModule']['nctId'] ?? '';
			$title = $protocol['identificationModule']['briefTitle'] ?? '';
			if ( ! preg_match( '/^NCT\d{8}$/D', $id ) || '' === $title ) {
				continue;
			}
			$status = $protocol['statusModule'] ?? array();
			$text = 'Registry status: ' . ( $status['overallStatus'] ?? 'unknown' )
				. '. Last update posted: ' . ( $status['lastUpdatePostDateStruct']['date'] ?? 'unknown' )
				. '. Results posted in registry: ' . ( empty( $study['hasResults'] ) ? 'no.' : 'yes.' )
				. "\n" . ( $protocol['descriptionModule']['briefSummary'] ?? '' );
			$out[] = $this->source( 'https://clinicaltrials.gov/study/' . $id, $title, 'trial registry', $text, $status['studyFirstPostDateStruct']['date'] ?? '', $protocol['sponsorCollaboratorsModule']['leadSponsor']['name'] ?? '' );
		}
		return $out;
	}

	private function source( $url, $title, $type, $text, $date, $author ) {
		return array(
			'url' => $url, 'title' => wp_strip_all_tags( $title ), 'type' => 'web',
			'type_label' => ucfirst( $type ), 'evidence_type' => $type, 'text' => $this->excerpt( $text ),
			'published' => $date, 'speaker_or_author' => $author,
		);
	}
	private function excerpt( $text ) {
		$text = trim( wp_strip_all_tags( $text ) );
		if ( strlen( $text ) <= 2600 ) {
			return $text;
		}
		$excerpt = '';
		foreach ( preg_split( '/(?<=[.!?])\s+/u', $text ) as $sentence ) {
			if ( strlen( $excerpt ) + strlen( $sentence ) + 1 > 2600 ) {
				break;
			}
			$excerpt .= ( '' === $excerpt ? '' : ' ' ) . $sentence;
		}
		return $excerpt;
	}

}
