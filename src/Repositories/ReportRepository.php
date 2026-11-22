<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Repositories;

use NimblePlugins\LeadToCash\Services\FiguresScope;
use NimblePlugins\LeadToCash\Services\LeadAttribution;
use NimblePlugins\LeadToCash\Services\SalesScope;
use NimblePlugins\LeadToCash\Services\UninvoicedValue;
use NimblePlugins\LeadToCash\Services\ContactPii;
use NimblePlugins\LeadToCash\Services\CompanySettings;
use NimblePlugins\LeadToCash\Services\CreditedInvoices;
use NimblePlugins\LeadToCash\Services\Crypto;
use NimblePlugins\LeadToCash\Services\ReportMath;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only analytics over plugin-owned transactional tables.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated fragments are access-scope clauses built from integers: every value passes intval() and a >0 filter in AccessScope::sqlIn() and FiguresScope::clause(), and every column and alias is a literal at the call site. Values from a request are always bound with placeholders. See the invariant documented on those two methods.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Same invariant: the interpolated fragments are integer-only access-scope clauses and table names from $wpdb->prefix, while every request value is bound. The placeholder counts are miscounted because the WHERE clause is assembled before prepare() sees it; the placeholders and their arguments are built together in the same function.
final class ReportRepository {

	/**
	 * Which clock an enquiry is counted on.
	 *
	 * created_at is when the row was made; intake_received_at is when the
	 * customer reached out. For everything arriving through the website the two
	 * are the same moment, so nothing changes there. For an enquiry typed in
	 * later they are not, and the week and month counts are asking about the
	 * second one: an enquiry received in July and written down in October is a
	 * July enquiry, and counting it in October takes it away from July as well
	 * as adding it to October.
	 *
	 * Defined once. Five queries need it, and five copies of the same
	 * expression is five chances for one of them to be forgotten.
	 */
	private const RECEIVED_AT = LeadRepository::RECEIVED_AT_SQL;
	public function __construct( private readonly Crypto $crypto ) {}

	/** @return array<string,mixed> */
	public function get( string $from, string $to ): array {
		global $wpdb;
		$from = $this->date( $from, gmdate( 'Y-m-01' ) );
		$to = $this->date( $to, gmdate( 'Y-m-d' ) );
		$start = $from . ' 00:00:00';
		$end = $to . ' 23:59:59';
		/*
		 * A credited invoice is not turnover, and its credit note is not a
		 * negative sale. Left in, the pair shows up as revenue that was
		 * received and then returned - and worse, an invoice cancelled in full
		 * still counts as paid, because the money that settles it is the credit
		 * note. Both sides leave the report together.
		 */
		$credited = new CreditedInvoices( $this->crypto );
		$notCredited = $credited->sqlExclusion();
		// 'i.id': the exclusion lands inside a correlated subquery where both
		// tables carry an id, so it says which one it means.
		$jobValue = $this->jobValue( $credited->sqlExclusion( 'i.id' ) );
		$leadRows = $wpdb->get_results( $wpdb->prepare( 'SELECT status,source,medium,COUNT(*) count FROM %i WHERE company_id=1 AND ' . self::RECEIVED_AT . ' BETWEEN %s AND %s' . SalesScope::leadClause() . FiguresScope::clause() . ' GROUP BY status,source,medium', $wpdb->prefix . 'nimble_ltc_leads', $start, $end ), ARRAY_A ) ?: array();
		$quoteRows = $wpdb->get_results( $wpdb->prepare( 'SELECT status,COUNT(*) count,SUM(total_minor) total,SUM(subtotal_minor) subtotal FROM %i WHERE company_id=1 AND created_at BETWEEN %s AND %s' . FiguresScope::clause() . ' GROUP BY status', $wpdb->prefix . 'nimble_ltc_quotes', $start, $end ), ARRAY_A ) ?: array();
		$invoiceRows = $wpdb->get_results( $wpdb->prepare( 'SELECT status,COUNT(*) count,SUM(total_minor) total,SUM(subtotal_minor) subtotal FROM %i WHERE company_id=1 AND created_at BETWEEN %s AND %s' . $notCredited . FiguresScope::clause() . ' GROUP BY status', $wpdb->prefix . 'nimble_ltc_invoices', $start, $end ), ARRAY_A ) ?: array();
		$months = $wpdb->get_results( $wpdb->prepare( "SELECT DATE_FORMAT(COALESCE(paid_at,created_at),'%%Y-%%m') month,SUM(CASE WHEN status='paid' THEN total_minor ELSE 0 END) paid_minor,SUM(total_minor) invoiced_minor,SUM(CASE WHEN status='paid' THEN subtotal_minor ELSE 0 END) paid_subtotal_minor,SUM(subtotal_minor) invoiced_subtotal_minor FROM %i WHERE company_id=1 AND created_at BETWEEN %s AND %s " . $notCredited . FiguresScope::clause() . " GROUP BY month ORDER BY month", $wpdb->prefix . 'nimble_ltc_invoices', $start, $end ), ARRAY_A ) ?: array();
		$paymentDays = (float) ( $wpdb->get_var( $wpdb->prepare( "SELECT AVG(TIMESTAMPDIFF(SECOND,booked_at,paid_at) / 86400.0) FROM %i WHERE company_id=1 AND status='paid' AND booked_at IS NOT NULL AND paid_at IS NOT NULL AND paid_at BETWEEN %s AND %s AND paid_at>=booked_at" . $notCredited . FiguresScope::clause(), $wpdb->prefix . 'nimble_ltc_invoices', $start, $end ) ) ?: 0 );

		$sources=array(); $channels=array(); $leadStatuses=array(); $leadTotal=0; $won=0; $lost=0;
		foreach ( $leadRows as $row ) {
			$count=(int)$row['count']; $leadTotal+=$count;
			$sources[(string)$row['source']]=($sources[(string)$row['source']]??0)+$count;
			/*
			 * Og det samme talt med mediet ved siden af.
			 *
			 * Google giver elleve henvendelser - men betalte vi for dem? Kilden
			 * alene kan ikke svare, og det er hele grunden til at mediet gemmes.
			 * 'sources' bevares uroert, saa alt der laeser rapporten i dag
			 * taeller praecis som foer.
			 */
			$medium=trim((string)($row['medium']??''));
			$key=$medium===''?(string)$row['source']:(string)$row['source'].'|'.$medium;
			$channels[$key]=($channels[$key]??0)+$count;
			$leadStatuses[(string)$row['status']]=($leadStatuses[(string)$row['status']]??0)+$count;
			if($row['status']==='won'){$won+=$count;} if($row['status']==='lost'){$lost+=$count;}
		}
		$decided=$won+$lost; $open=max(0,$leadTotal-$decided);
		$winRate=$decided>0?round($won*100/$decided,1):0;
		$leadToCustomer=$leadTotal>0?round($won*100/$leadTotal,1):0;
		$quotes=$this->summarize($quoteRows); $invoices=$this->summarize($invoiceRows);
		$terms=$this->paymentTerms($start,$end,$notCredited);
		$wonValue=$this->wonLeadValue($start,$end,$credited->sqlExclusion('i.id'));
		$enquiryRate=$this->enquiryRate($from,$to,$start,$end);
		$payments=$this->payments($start,$end,$notCredited);
		return array(
			'period'=>array('from'=>$from,'to'=>$to),
			'kpis'=>array(
				'leads'=>$leadTotal,'won'=>$won,'lost'=>$lost,'open'=>$open,
				'lead_conversion'=>$winRate,'win_rate'=>$winRate,'lead_to_customer'=>$leadToCustomer,
				'quote_value_minor'=>$quotes['total_minor'],'quote_value_ex_vat_minor'=>$quotes['subtotal_minor'],
				'won_quote_value_minor'=>$quotes['by_status']['won']['total_minor']??0,'won_quote_value_ex_vat_minor'=>$quotes['by_status']['won']['subtotal_minor']??0,
				'accepted_quote_value_minor'=>$quotes['by_status']['won']['total_minor']??0,'accepted_quote_value_ex_vat_minor'=>$quotes['by_status']['won']['subtotal_minor']??0,
				'invoiced_minor'=>$invoices['total_minor'],'invoiced_ex_vat_minor'=>$invoices['subtotal_minor'],
				'paid_minor'=>$invoices['by_status']['paid']['total_minor']??0,'paid_ex_vat_minor'=>$invoices['by_status']['paid']['subtotal_minor']??0,
				'outstanding_minor'=>max(0,$invoices['total_minor']-($invoices['by_status']['paid']['total_minor']??0)),
				'outstanding_ex_vat_minor'=>max(0,$invoices['subtotal_minor']-($invoices['by_status']['paid']['subtotal_minor']??0)),
				'average_payment_days'=>round($paymentDays,1),
				// The waterfall lives on won_lead_value; it is mirrored here so the
				// report's tile row can read every figure it shows from one place.
				'won_value_ex_vat_minor'=>$wonValue['won_value_total_ex_vat_minor']??0,
				'won_value_minor'=>$wonValue['won_value_total_minor']??0,
				/*
				 * Value is what the jobs are worth. An enquiry or a customer on
				 * its own is worth nothing until somebody writes down what the
				 * work costs, so these two are counted on jobs and nowhere else.
				 *
				 * Deliberately outside the period. A budget has no date - only
				 * the invoice that eventually settles it does - so bounding it
				 * by when the job happened to be created would make the figure
				 * jump for reasons that have nothing to do with the business.
				 * Invoiced revenue above is period-bound as it always was.
				 */
				'job_expected_ex_vat_minor'=>$jobValue['expected_ex_vat_minor'],
				/*
				 * Hvad der er vundet og ikke faktureret, opgjort som kundelisten
				 * goer det: opgavebudget hvor der ikke er faktureret, ellers
				 * estimatet paa henvendelsen, og aldrig to kilder paa samme
				 * henvendelse.
				 *
				 * job_expected ovenfor staar uroert - noget laeser det - men det
				 * kan ikke laegges til det fakturerede: det udelukker kun en
				 * opgave, hvis fakturaen peger direkte paa den, og de fleste
				 * bilag her peger paa henvendelsen i stedet. En opgave, der var
				 * betalt, blev derfor talt med baade som faktureret og som
				 * forventet.
				 */
				'uninvoiced_value_ex_vat_minor'=>array_sum( ( new UninvoicedValue( $this->crypto ) )->byContact() ),
				'job_expected_count'=>$jobValue['expected_count'],
			),
			'lead_statuses'=>$leadStatuses,'sources'=>$sources,'channels'=>$channels,'quotes'=>$quotes['by_status'],'invoices'=>$invoices['by_status'],
			// Both bases are sent. The report reads the VAT-exclusive one - VAT is
			// collected on the state's behalf and is not turnover - while the
			// inclusive figures stay for anything that needs what was actually
			// invoiced.
			'months'=>array_map(static fn($r)=>array('month'=>$r['month'],'paid_minor'=>(int)$r['paid_minor'],'invoiced_minor'=>(int)$r['invoiced_minor'],'paid_subtotal_minor'=>(int)$r['paid_subtotal_minor'],'invoiced_subtotal_minor'=>(int)$r['invoiced_subtotal_minor']),$months),
			'payment_terms'=>$terms,
			'payments'=>$payments,
			'won_lead_value'=>$wonValue,
			'enquiry_rate'=>$enquiryRate,
			'enquiry_weeks'=>$this->enquiryWeeks($from,$to),
		);
	}

	/** @return array<string,mixed> */
	private function paymentTerms(string $start,string $end,string $notCredited=''):array{
		global $wpdb;
		$rows=$wpdb->get_results($wpdb->prepare("SELECT due_date,booked_at,snapshot_cipher FROM %i WHERE company_id=1 AND status IN ('finalized','sent','paid') AND booked_at BETWEEN %s AND %s AND total_minor>0".$notCredited.FiguresScope::clause()." ORDER BY booked_at",$wpdb->prefix.'nimble_ltc_invoices',$start,$end),ARRAY_A)?:array();
		$groups=array(); $sumDays=0; $count=0;
		foreach($rows as $row){
			$snapshot=$this->crypto->decryptArray((string)$row['snapshot_cipher']);
			if((string)($snapshot['document_type']??'invoice')==='credit_note'){continue;}
			$invoiceDate=(string)($snapshot['invoice_date']??substr((string)$row['booked_at'],0,10));
			$due=(string)($row['due_date']??'');
			$days=$this->daysBetween($invoiceDate,$due);
			if($days<0){continue;}
			$key=$days===0?'cash':(string)$days;
			if(!isset($groups[$key])){$groups[$key]=array('key'=>$key,'days'=>$days,'count'=>0,'custom_count'=>0);}
			$groups[$key]['count']++; $count++; $sumDays+=$days;
			if((string)($snapshot['payment_terms']??'custom')==='custom'){$groups[$key]['custom_count']++;}
		}
		usort($groups,static fn($a,$b)=>$a['days']<=>$b['days']);
		$most=null; foreach($groups as $g){if($most===null||$g['count']>$most['count']){$most=$g;}}
		return array('invoice_count'=>$count,'average_days'=>$count?round($sumDays/$count,1):0,'most_used'=>$most,'items'=>array_values($groups));
	}

	/** @return array<string,mixed> */
	private function payments(string $start,string $end,string $notCredited=''):array{
		global $wpdb;
		$invoices=$wpdb->get_results($wpdb->prepare("SELECT id,public_id,subtotal_minor,total_minor,currency,booked_at,paid_at FROM %i WHERE company_id=1 AND status='paid' AND paid_at BETWEEN %s AND %s AND total_minor>0".$notCredited.FiguresScope::clause()." ORDER BY paid_at",$wpdb->prefix.'nimble_ltc_invoices',$start,$end),ARRAY_A)?:array();
		if($invoices===array()){return array('summary'=>array('count'=>0,'paid_ex_vat_minor'=>0,'fee_minor'=>0,'fee_minor_all'=>$this->feeTotalAll($start,$end),'net_after_fee_ex_vat_minor'=>0,'fee_known_count'=>0,'fee_coverage_pct'=>0,'effective_fee_pct'=>0),'methods'=>array());}
		$ids=array_map(static fn($r)=>(int)$r['id'],$invoices); $ph=implode(',',array_fill(0,count($ids),'%d'));
		$sql='SELECT invoice_id,method,provider,source,gross_minor,fee_minor,net_minor,paid_at FROM '.$wpdb->prefix.'nimble_ltc_payments WHERE company_id=1 AND invoice_id IN ('.$ph.') ORDER BY paid_at';
		$paymentRows=$wpdb->get_results($wpdb->prepare($sql,...$ids),ARRAY_A)?:array();
		$byInvoice=array(); foreach($paymentRows as $p){$byInvoice[(int)$p['invoice_id']][]=$p;}
		$methods=array(); $paidEx=0; $feeTotal=0; $feeKnown=0; $knownBase=0;
		foreach($invoices as $inv){
			$paidEx+=(int)$inv['subtotal_minor']; $rows=$byInvoice[(int)$inv['id']]??array();
			if($rows===array()){$rows=array(array('method'=>'unknown','provider'=>'','source'=>'legacy','gross_minor'=>(int)$inv['total_minor'],'fee_minor'=>null,'net_minor'=>null,'paid_at'=>$inv['paid_at']));}
			// Current LTC settlement is full-invoice. If an integration later emits
			// multiple partial rows, allocate subtotal proportionally to gross.
			$totalGross=max(1,array_sum(array_map(static fn($p)=>(int)($p['gross_minor']??0),$rows)));
			foreach($rows as $p){
				$method=(string)($p['method']??'unknown'); $provider=(string)($p['provider']??''); $source=(string)($p['source']??'legacy');
				$key=$method.'|'.$provider.'|'.$source; $gross=max(0,(int)($p['gross_minor']??0));
				$saleEx=(int)round(((int)$inv['subtotal_minor'])*($gross/$totalGross));
				if(!isset($methods[$key])){$methods[$key]=array('method'=>$method,'provider'=>$provider,'source'=>$source,'count'=>0,'paid_ex_vat_minor'=>0,'fee_minor'=>0,'fee_known_count'=>0,'payment_days_sum'=>0.0,'payment_days_count'=>0);}
				$methods[$key]['count']++; $methods[$key]['paid_ex_vat_minor']+=$saleEx;
				if($p['fee_minor']!==null){$f=max(0,(int)$p['fee_minor']);$methods[$key]['fee_minor']+=$f;$methods[$key]['fee_known_count']++;$feeTotal+=$f;$feeKnown++;$knownBase+=$saleEx;}
				$days=$this->secondsBetween((string)$inv['booked_at'],(string)$inv['paid_at'])/86400;
				if($days>=0){$methods[$key]['payment_days_sum']+=$days;$methods[$key]['payment_days_count']++;}
			}
		}
		$out=array(); foreach($methods as $m){$m['average_payment_days']=$m['payment_days_count']?round($m['payment_days_sum']/$m['payment_days_count'],1):0;unset($m['payment_days_sum'],$m['payment_days_count']);$out[]=$m;}
		usort($out,static fn($a,$b)=>$b['count']<=>$a['count']);
		$count=count($invoices); $coverage=$count?round($feeKnown*100/$count,1):0; $feePct=$knownBase>0?round($feeTotal*100/$knownBase,2):0;
		return array('summary'=>array('count'=>$count,'paid_ex_vat_minor'=>$paidEx,'fee_minor'=>$feeTotal,'fee_minor_all'=>$this->feeTotalAll($start,$end),'net_after_fee_ex_vat_minor'=>max(0,$paidEx-$feeTotal),'fee_known_count'=>$feeKnown,'fee_coverage_pct'=>$coverage,'effective_fee_pct'=>$feePct),'methods'=>$out);
	}

	/**
	 * Gebyrerne som de er, uden undtagne kunder.
	 *
	 * Resten af kortet viser forretningens tal, hvor en testkunde ikke hører
	 * til. Men afstemningen mod regnskabet gør: bilaget for gebyret findes i
	 * Dinero, også for en testfaktura, og holdes det op mod et tal, der har
	 * fravalgt det, opstår der en difference, ingen kan finde.
	 *
	 * Derfor to tal. Det ene til læseren, det andet til afstemningen.
	 */
	private function feeTotalAll( string $start, string $end ): int {
		global $wpdb;
		$sql = 'SELECT COALESCE(SUM(p.fee_minor),0) FROM ' . $wpdb->prefix . 'nimble_ltc_payments p'
			. ' INNER JOIN ' . $wpdb->prefix . 'nimble_ltc_invoices i ON i.id=p.invoice_id AND i.company_id=p.company_id'
			. " WHERE p.company_id=1 AND i.status='paid' AND i.paid_at BETWEEN %s AND %s AND p.fee_minor IS NOT NULL";
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from $wpdb->prefix only.
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $start, $end ) );
	}

	/**
	 * What a won enquiry is worth.
	 *
	 * The unit is the enquiry, not the invoice. A job billed on account and then
	 * finally produces two invoices, and per-invoice averages would read that as
	 * the work having been worth half as much.
	 *
	 * Won enquiries that have not been invoiced yet are left out of the average
	 * rather than counted as zero - they are unfinished, not worthless - and
	 * both counts are returned so the gap stays visible.
	 *
	 * @return array<string,mixed>
	 */
	/**
	 * The estimate written on an enquiry, from its encrypted details.
	 *
	 * A blob that cannot be decrypted is worth nothing here - a report must not
	 * fail because one row's key has moved - and an enquiry with no estimate is
	 * indistinguishable from one whose estimate is zero, which is correct: both
	 * mean nobody has put a number on it.
	 */
	private function leadEstimate( string $cipher ): int {
		if ( trim( $cipher ) === '' ) {
			return 0;
		}
		try {
			$details = $this->crypto->decryptArray( $cipher );
		} catch ( \Throwable ) {
			return 0;
		}
		return is_array( $details ) ? max( 0, (int) ( $details['estimated_value_minor'] ?? 0 ) ) : 0;
	}

	/**
	 * Vundet vaerdi for en periode, uden resten af rapporten.
	 *
	 * Hovedsiden skal vise det samme tal som Rapporter for den samme maaned.
	 * Regnede man det ud hvert sit sted, ville de to tal drive fra hinanden -
	 * og det er netop den slags, der lod det samme ord staa med to forskellige
	 * beloeb paa to skaerme. Derfor én beregning med to laesere.
	 *
	 * Vaerdien foelger den samme traperaekke som rapporten: faktura, dernaest
	 * tilbud, dernaest opgavebudget, dernaest estimat paa henvendelsen.
	 *
	 * @return array{ex_vat_minor:int,total_minor:int,won_count:int}
	 */
	public function wonValueForPeriod( string $from, string $to ): array {
		$from  = $this->date( $from, gmdate( 'Y-m-01' ) );
		$to    = $this->date( $to, gmdate( 'Y-m-d' ) );
		$value = $this->wonLeadValue(
			$from . ' 00:00:00',
			$to . ' 23:59:59',
			( new CreditedInvoices( $this->crypto ) )->sqlExclusion()
		);
		return array(
			'ex_vat_minor' => (int) ( $value['won_value_total_ex_vat_minor'] ?? 0 ),
			'total_minor'  => (int) ( $value['won_value_total_minor'] ?? 0 ),
			'won_count'    => (int) ( $value['won_count'] ?? 0 ),
			'leads'        => $this->wonValueLeadRows( $value['won_value_per_lead'] ?? array() ),
		);
	}

	/**
	 * Henvendelserne bag beloebet, stoerst foerst.
	 *
	 * Et tal, man ikke kan se bagsiden af, kan ikke efterproeves - og en
	 * henvisning til et andet skaermbillede er ikke en udspecificering. Her
	 * gives hver henvendelse med det beloeb, den bidrager med, og hvor
	 * beloebet kommer fra, saa raekkerne kan laegges sammen i haanden.
	 *
	 * Vaerdierne er dem beregningen allerede naaede frem til; der regnes intet
	 * om.
	 *
	 * @param array<int,array{ex_vat_minor:int,tier:string}> $perLead
	 * @return list<array{public_id:string,customer:string,subject:string,ex_vat_minor:int,tier:string}>
	 */
	private function wonValueLeadRows( array $perLead ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', array_keys( $perLead ) ), static fn ( int $id ): bool => $id > 0 ) );
		if ( $ids === array() ) {
			return array();
		}
		$ph = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// Ids stammer fra beregningen ovenfor og er heltal; alt andet er faste
		// tabelnavne fra $wpdb->prefix.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.id, l.public_id, l.details_cipher, c.pii_cipher
				   FROM {$wpdb->prefix}nimble_ltc_leads l
				   LEFT JOIN {$wpdb->prefix}nimble_ltc_contacts c ON c.id = l.contact_id AND c.company_id = l.company_id
				  WHERE l.company_id = 1 AND l.id IN ($ph)",
				...$ids
			),
			ARRAY_A
		) ?: array();

		$leads = array();
		foreach ( $rows as $row ) {
			$id = (int) ( $row['id'] ?? 0 );
			if ( ! isset( $perLead[ $id ] ) ) {
				continue;
			}
			$details = $this->crypto->decryptArray( (string) ( $row['details_cipher'] ?? '' ) );
			$pii     = $this->crypto->decryptArray( (string) ( $row['pii_cipher'] ?? '' ) );
			$leads[] = array(
				'public_id'    => (string) ( $row['public_id'] ?? '' ),
				'customer'     => ContactPii::displayName( is_array( $pii ) ? $pii : array() ),
				'subject'      => (string) ( is_array( $details ) ? ( $details['subject'] ?? '' ) : '' ),
				'ex_vat_minor' => (int) $perLead[ $id ]['ex_vat_minor'],
				'tier'         => (string) $perLead[ $id ]['tier'],
			);
		}
		usort( $leads, static fn ( array $a, array $b ): int => $b['ex_vat_minor'] <=> $a['ex_vat_minor'] );
		return $leads;
	}

	private function wonLeadValue( string $start, string $end, string $notCredited ): array {
		// $notCredited must already be aliased to the invoice table - see get().
		global $wpdb;

		$empty = array(
			'won_count'=>0,'invoiced_count'=>0,'invoice_count'=>0,
			'total_ex_vat_minor'=>0,'average_ex_vat_minor'=>0,'median_ex_vat_minor'=>0,
			'lowest_ex_vat_minor'=>0,'highest_ex_vat_minor'=>0,'average_per_invoice_ex_vat_minor'=>0,
			'via_contact_count'=>0,'unattributed_count'=>0,
			'backlog_ex_vat_minor'=>0,'backlog_lead_count'=>0,'unpriced_count'=>0,
			'estimated_count'=>0,'estimated_average_ex_vat_minor'=>0,'estimated_median_ex_vat_minor'=>0,
			'group_invoiced_count'=>0,'group_priced_not_invoiced_count'=>0,'group_unpriced_count'=>0,
			'group_invoiced_lead_ids'=>array(),'group_priced_not_invoiced_lead_ids'=>array(),'group_unpriced_lead_ids'=>array(),
			'backlog_lead_ids'=>array(),
			'known_value_count'=>0,'known_value_total_ex_vat_minor'=>0,'known_value_average_ex_vat_minor'=>0,
			'known_value_median_ex_vat_minor'=>0,'unknown_value_count'=>0,
			'won_value_total_ex_vat_minor'=>0,'won_value_total_minor'=>0,'won_value_from_invoice_count'=>0,'won_value_from_quote_count'=>0,
			'won_value_from_job_count'=>0,'won_value_from_estimate_count'=>0,'won_value_without_source_count'=>0,
		);
		// Counted even when nothing was won in the period: invoices that trace
		// to no won enquiry at all are exactly what an empty card should be
		// explaining.
		$orphanInvoices = $this->invoicesWithoutWonLead( $start, $end, $notCredited );
		$empty['unattributed_count'] = $orphanInvoices;

		// The enquiry's own estimate is not a column: it lives in the encrypted
		// details blob, so it is decrypted per row rather than selected.
		$wonInPeriod = $wpdb->get_results( $wpdb->prepare( "SELECT id,contact_id,details_cipher FROM %i WHERE company_id=1 AND status='won' AND won_at IS NOT NULL AND won_at BETWEEN %s AND %s" . SalesScope::leadClause() . FiguresScope::clause(), $wpdb->prefix . 'nimble_ltc_leads', $start, $end ), ARRAY_A ) ?: array();
		if ( $wonInPeriod === array() ) { return $empty; }

		$periodLeadIds = array();
		$contactIds    = array();
		$leadEstimates = array();
		foreach ( $wonInPeriod as $row ) {
			$periodLeadIds[ (int) $row['id'] ] = 0;
			$leadEstimates[ (int) $row['id'] ] = $this->leadEstimate( (string) ( $row['details_cipher'] ?? '' ) );
			// A NULL contact_id casts to 0, and a bucket keyed 0 would pool the
			// won enquiries of every contactless lead and hand an invoice to a
			// stranger's enquiry. Only real customers get a bucket.
			if ( (int) $row['contact_id'] > 0 ) { $contactIds[ (int) $row['contact_id'] ] = true; }
		}
		$contactIds = array_keys( $contactIds );
		// An id no row can hold, purely to keep the IN list syntactically valid.
		// Zero would undo the guard above: it would match every contactless
		// invoice and pool every contactless won lead into one bucket.
		if ( $contactIds === array() ) { $contactIds = array( -1 ); }

		/*
		 * Every won enquiry of those customers, not only the ones won inside the
		 * period: an invoice with no enquiry of its own is placed on the
		 * enquiry that was won most recently before it, and that enquiry may
		 * well have been won earlier than the period being reported on. Leaving
		 * the older ones out would push their invoices onto a later enquiry and
		 * inflate this period.
		 */
		$ph        = implode( ',', array_fill( 0, count( $contactIds ), '%d' ) );
		$wonByContact = array();
		$wonSql = "SELECT id,contact_id,won_at FROM {$wpdb->prefix}nimble_ltc_leads WHERE company_id=1 AND status='won' AND won_at IS NOT NULL AND contact_id IN ($ph)" . SalesScope::leadClause() . FiguresScope::clause() . ' ORDER BY won_at,id';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; the list is %d placeholders, the ids are bound.
		$rows = $wpdb->get_results( $wpdb->prepare( $wonSql, ...$contactIds ), ARRAY_A ) ?: array();
		foreach ( $rows as $row ) { $wonByContact[ (int) $row['contact_id'] ][] = array( 'id'=>(int) $row['id'], 'won_at'=>(string) $row['won_at'] ); }

		$leadPh   = implode( ',', array_fill( 0, count( $periodLeadIds ), '%d' ) );
		$args     = array_merge( $contactIds, array_keys( $periodLeadIds ), array_keys( $periodLeadIds ) );
		/*
		 * 'booked' belongs in the list. It is what this plugin calls a
		 * finalized invoice in several places - normalizeStatus() maps it
		 * straight to 'finalized' - and leaving it out would show a customer
		 * as uninvoiced here while the dashboard counts the same invoice as
		 * outstanding turnover.
		 */
		$invoiceSql = "SELECT i.id,i.contact_id,i.lead_id,i.subtotal_minor,i.total_minor,COALESCE(i.booked_at,i.created_at) doc_at,j.lead_id job_lead_id
			 FROM {$wpdb->prefix}nimble_ltc_invoices i
			 LEFT JOIN {$wpdb->prefix}nimble_ltc_jobs j ON j.id=i.job_id AND j.company_id=1
			 WHERE i.company_id=1 AND i.status IN ('finalized','booked','sent','paid')
			   AND (i.contact_id IN ($ph) OR i.lead_id IN ($leadPh) OR j.lead_id IN ($leadPh))" . $notCredited . FiguresScope::clause( 'i' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from $wpdb->prefix; the lists are %d placeholders and the ids are bound. $notCredited is a list of integer row ids built in CreditedInvoices.
		$invoices = $wpdb->get_results( $wpdb->prepare( $invoiceSql, ...$args ), ARRAY_A ) ?: array();

		$values = $periodLeadIds;
		$valuesIncl = $periodLeadIds;
		$invoicedLeadIds = array();
		$invoiceCount = 0; $viaContact = 0;
		foreach ( $invoices as $invoice ) {
			$leadId  = (int) ( $invoice['lead_id'] ?? 0 ) ?: (int) ( $invoice['job_lead_id'] ?? 0 );
			$viaStep3 = false;
			if ( $leadId <= 0 ) {
				$leadId   = $this->leadForInvoice( $wonByContact[ (int) $invoice['contact_id'] ] ?? array(), (string) $invoice['doc_at'] );
				$viaStep3 = $leadId > 0;
			}
			if ( $leadId <= 0 || ! array_key_exists( $leadId, $values ) ) { continue; }

			$amount = (int) $invoice['subtotal_minor'];
			$values[ $leadId ] += $amount;
			$valuesIncl[ $leadId ] += (int) $invoice['total_minor'];
			$invoicedLeadIds[ $leadId ] = true;

			/*
			 * Credit notes are stored as negative rows in the same table. They
			 * net off the amount, which is right, but counting one as a second
			 * invoice would drag the per-invoice average down for work that was
			 * only ever billed once.
			 */
			if ( $amount >= 0 ) { $invoiceCount++; }
			if ( $viaStep3 ) { $viaContact++; }
		}

		/*
		 * What each enquiry was sold for, whether or not it has been billed.
		 *
		 * Without this the average is built on the enquiries that finished
		 * first, and small quick jobs finish first - so the figure a capacity
		 * decision rests on is biased downwards by the very work that is taking
		 * the capacity. The accepted quote is what the customer agreed to;
		 * where there is none, the job's own budget, which this plugin already
		 * treats as an excluding-VAT figure when a job has no invoices
		 * (JobRepository::economy_ex_vat_minor).
		 *
		 * Summed rather than taken singly: accepting a second quote on the same
		 * enquiry is a second piece of agreed work, not a revision - a quote
		 * cannot leave 'won' once it is there.
		 */
		$contracted = array_fill_keys( array_keys( $periodLeadIds ), 0 );
		$quoted     = array_fill_keys( array_keys( $periodLeadIds ), 0 );
		$budgeted   = array_fill_keys( array_keys( $periodLeadIds ), 0 );
		$quotedIncl = array_fill_keys( array_keys( $periodLeadIds ), 0 );
		$quoteSql = "SELECT lead_id,SUM(subtotal_minor) amount,SUM(total_minor) amount_incl FROM {$wpdb->prefix}nimble_ltc_quotes WHERE company_id=1 AND status='won' AND lead_id IN ($leadPh) GROUP BY lead_id";
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; the list is %d placeholders and the ids are bound.
		foreach ( $wpdb->get_results( $wpdb->prepare( $quoteSql, ...array_keys( $periodLeadIds ) ), ARRAY_A ) ?: array() as $row ) {
			$contracted[ (int) $row['lead_id'] ] = (int) $row['amount'];
			$quoted[ (int) $row['lead_id'] ]     = (int) $row['amount'];
			$quotedIncl[ (int) $row['lead_id'] ] = (int) $row['amount_incl'];
		}
		/*
		 * Jobs are attributed the way invoices are, and for the same reason: most
		 * of them carry no lead_id. A job started from a customer rather than
		 * from the enquiry has nothing linking it back, and matching only on
		 * lead_id left the great majority of the work invisible here - the
		 * report showed a won value far below the jobs list's own total, which
		 * cannot be true when the jobs came from those enquiries.
		 *
		 * So: the job's own lead when it has one, otherwise the customer's
		 * enquiry that was won most recently before the job was created.
		 */
		$jobSql = "SELECT lead_id,contact_id,budget_minor,created_at FROM {$wpdb->prefix}nimble_ltc_jobs
			 WHERE company_id=1 AND budget_minor<>0 AND (lead_id IN ($leadPh) OR contact_id IN ($ph))" . FiguresScope::clause();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; the lists are %d placeholders and the ids are bound.
		$jobRows = $wpdb->get_results( $wpdb->prepare( $jobSql, ...array_merge( array_keys( $periodLeadIds ), $contactIds ) ), ARRAY_A ) ?: array();
		foreach ( $jobRows as $row ) {
			$leadId = (int) ( $row['lead_id'] ?? 0 );
			if ( $leadId <= 0 ) {
				$leadId = $this->leadForInvoice( $wonByContact[ (int) $row['contact_id'] ] ?? array(), (string) $row['created_at'] );
			}
			if ( $leadId <= 0 || ! array_key_exists( $leadId, $budgeted ) ) { continue; }
			$budgeted[ $leadId ] += (int) $row['budget_minor'];
		}
		foreach ( $budgeted as $leadId => $amount ) {
			if ( $amount > 0 && ( $contracted[ $leadId ] ?? 0 ) <= 0 ) { $contracted[ $leadId ] = (int) $amount; }
		}

		/*
		 * What every won enquiry is worth, from the most reliable source it has.
		 *
		 * Invoice, then accepted quote, then the job's projected economy, then
		 * the estimate written on the enquiry itself. One source per enquiry,
		 * never a sum across them - they are four answers to the same question,
		 * not four pieces of the same amount.
		 *
		 * Deliberately a priority and not a max. What has been realised always
		 * wins: an enquiry quoted at 100.000 and invoiced 20.000 counts as
		 * 20.000, and the 80.000 counts as nothing anywhere until the day it
		 * is invoiced. A quote is a guess, an invoice is a fact, and a guess
		 * does not get to outrank the fact that replaced it.
		 *
		 * The tier counts travel with the total because the total alone cannot
		 * be judged: the same 67.000 kr means one thing when it rests on
		 * invoices and quite another when it rests on guesses.
		 */
		$wonValueTotal = 0;
		$wonValueTotalIncl = 0;
		$tierCounts = array( 'invoice' => 0, 'quote' => 0, 'job' => 0, 'estimate' => 0, 'none' => 0 );
		/*
		 * A job's projected economy and an enquiry's estimate are kept without
		 * VAT and without a VAT figure - nobody has decided a rate for work that
		 * has not been billed. The standard rate is applied so the small print
		 * on the card can still be filled in; it is an estimate of an estimate,
		 * which is what the card says it is.
		 */
		$vatRate = (int) ( ( new CompanySettings() )->get()['default_vat_rate'] ?? 0 );
		$withVat = static function ( int $exVat ) use ( $vatRate ): int {
			return $vatRate > 0 ? (int) round( $exVat * ( 100 + $vatRate ) / 100 ) : $exVat;
		};

		$backlog = 0; $backlogLeads = 0; $unpriced = 0;
		$estimates = array();
		/*
		 * The three groups are worked out in one place, from one description of
		 * each enquiry, so they cannot drift apart. They used to be counted by
		 * three separate conditions, and one of them - what is left to bill -
		 * is not a status at all: an invoiced enquiry billed in part satisfied
		 * it too, and the groups then summed to more than the enquiries they
		 * were grouping.
		 */
		$shape = array();
		/*
		 * Vaerdien pr. henvendelse gemmes undervejs.
		 *
		 * Totalen alene kan ikke efterproeves - det var netop derfor kortet
		 * paa Hovedsiden maatte henvise til rapporten i stedet for at vise,
		 * hvad beloebet bestaar af. Her falder tallene alligevel ud af
		 * traperaekken, saa de samles op frem for at blive lagt sammen og
		 * glemt. Samme beregning, ingen ny.
		 */
		$perLead = array();
		foreach ( array_keys( $periodLeadIds ) as $leadId ) {
			if ( isset( $invoicedLeadIds[ $leadId ] ) ) {
				$wonValueTotal     += (int) $values[ $leadId ];
				$wonValueTotalIncl += (int) $valuesIncl[ $leadId ];
				$perLead[ $leadId ] = array( 'ex_vat_minor' => (int) $values[ $leadId ], 'tier' => 'invoice' );
				$tierCounts['invoice']++;
			} elseif ( (int) ( $quoted[ $leadId ] ?? 0 ) > 0 ) {
				$wonValueTotal     += (int) $quoted[ $leadId ];
				$wonValueTotalIncl += (int) $quotedIncl[ $leadId ];
				$perLead[ $leadId ] = array( 'ex_vat_minor' => (int) $quoted[ $leadId ], 'tier' => 'quote' );
				$tierCounts['quote']++;
			} elseif ( (int) ( $budgeted[ $leadId ] ?? 0 ) > 0 ) {
				$wonValueTotal     += (int) $budgeted[ $leadId ];
				$wonValueTotalIncl += $withVat( (int) $budgeted[ $leadId ] );
				$perLead[ $leadId ] = array( 'ex_vat_minor' => (int) $budgeted[ $leadId ], 'tier' => 'job' );
				$tierCounts['job']++;
			} elseif ( (int) ( $leadEstimates[ $leadId ] ?? 0 ) > 0 ) {
				$wonValueTotal     += (int) $leadEstimates[ $leadId ];
				$wonValueTotalIncl += $withVat( (int) $leadEstimates[ $leadId ] );
				$perLead[ $leadId ] = array( 'ex_vat_minor' => (int) $leadEstimates[ $leadId ], 'tier' => 'estimate' );
				$tierCounts['estimate']++;
			} else {
				$tierCounts['none']++;
			}
		}

		foreach ( array_keys( $periodLeadIds ) as $leadId ) {
			$shape[ $leadId ] = array(
				'billed'      => (int) $values[ $leadId ],
				'agreed'      => (int) ( $contracted[ $leadId ] ?? 0 ),
				'has_invoice' => isset( $invoicedLeadIds[ $leadId ] ),
			);
		}
		$groups = ReportMath::wonGroups( $shape );
		$known  = ReportMath::knownValue( $shape );

		/*
		 * Fem kategorier, der udelukker hinanden, saa de altid summerer til de
		 * vundne henvendelser.
		 *
		 * De gamle taellere bliver staaende uroert ved siden af - noget laeser
		 * dem - men de kunne ikke bruges til at svare paa spoergsmaalet alene:
		 * unknown_value_count lagde estimater og det helt tomme i samme bunke
		 * og sagde elleve, mens won_value_without_source_count sagde ni om
		 * praecis den samme population. Begge tal var rigtige om hver sit, og
		 * det er netop derfor de ikke kunne staa alene.
		 *
		 * Et estimat er ikke en accepteret ordre og faar sin egen kategori. Et
		 * delvist faktureret stykke arbejde staar som faktureret - det er en
		 * delmaengde, ikke en sjette kategori - og beloebet, der endnu ikke er
		 * faktureret paa det, ligger i partly_invoiced_remaining_ex_vat_minor.
		 */
		$categories = array(
			'invoiced'                             => 0,
			'partly_invoiced'                      => 0,
			'partly_invoiced_remaining_ex_vat_minor' => 0,
			'agreed_not_invoiced'                  => 0,
			'estimated_only'                       => 0,
			'no_value'                             => 0,
		);
		foreach ( $shape as $leadId => $state ) {
			if ( ! empty( $state['has_invoice'] ) ) {
				++$categories['invoiced'];
				$remaining = (int) $state['agreed'] - (int) $state['billed'];
				if ( $remaining > 0 ) {
					++$categories['partly_invoiced'];
					$categories['partly_invoiced_remaining_ex_vat_minor'] += $remaining;
				}
				continue;
			}
			if ( (int) $state['agreed'] > 0 ) {
				++$categories['agreed_not_invoiced'];
				continue;
			}
			if ( (int) ( $leadEstimates[ $leadId ] ?? 0 ) > 0 ) {
				++$categories['estimated_only'];
				continue;
			}
			++$categories['no_value'];
		}
		$backlog      = $groups['backlog_minor'];
		$backlogLeads = count( $groups['backlog_lead_ids'] );
		$unpriced     = count( $groups['unpriced'] );

		/*
		 * Only enquiries that were actually invoiced carry an amount. A lead
		 * with invoices that net to zero after a partial credit is still an
		 * invoiced lead, so the list is built from which leads had invoices,
		 * not from which ones ended up above zero.
		 */
		$amounts = array();
		foreach ( array_keys( $invoicedLeadIds ) as $leadId ) { $amounts[] = (int) $values[ $leadId ]; }
		sort( $amounts );

		$count = count( $amounts );
		$total = array_sum( $amounts );

		return array(
			'value_categories_version'         => 1,
			'value_categories'                 => $categories,
			'won_count'                        => count( $periodLeadIds ),
			'invoiced_count'                   => $count,
			'invoice_count'                    => $invoiceCount,
			'total_ex_vat_minor'               => $total,
			'average_ex_vat_minor'             => $count > 0 ? (int) round( $total / $count ) : 0,
			'median_ex_vat_minor'              => (int) round( $this->median( $amounts ) ),
			'lowest_ex_vat_minor'              => $count > 0 ? $amounts[0] : 0,
			'highest_ex_vat_minor'             => $count > 0 ? $amounts[ $count - 1 ] : 0,
			'average_per_invoice_ex_vat_minor' => $invoiceCount > 0 ? (int) round( $total / $invoiceCount ) : 0,
			'via_contact_count'                => $viaContact,
			'unattributed_count'               => $orphanInvoices,
			/*
			 * Three groups that sum to won_count, and nothing else claiming to
			 * be a group. Every won enquiry is in exactly one of them.
			 */
			'group_invoiced_count'             => count( $groups['invoiced'] ),
			'group_priced_not_invoiced_count'  => count( $groups['priced'] ),
			'group_unpriced_count'             => count( $groups['unpriced'] ),
			'group_invoiced_lead_ids'          => $groups['invoiced'],
			'group_priced_not_invoiced_lead_ids' => $groups['priced'],
			'group_unpriced_lead_ids'          => $groups['unpriced'],
			/*
			 * What is agreed but not yet billed. An amount, not a group: it
			 * crosses all three, because an invoice can be a part payment.
			 */
			'backlog_ex_vat_minor'             => $backlog,
			'backlog_lead_count'               => $backlogLeads,
			'backlog_lead_ids'                 => $groups['backlog_lead_ids'],
			'unpriced_count'                   => $unpriced,
			// Won enquiries that have a value from somewhere, and what it is.
			// Nothing is guessed for the ones that have none; they are counted.
			'known_value_count'                => $known['known_count'],
			'known_value_total_ex_vat_minor'   => $known['total_minor'],
			'known_value_average_ex_vat_minor' => $known['average_minor'],
			'known_value_median_ex_vat_minor'  => $known['median_minor'],
			'unknown_value_count'              => $known['unknown_count'],
			// Kept under the old names so nothing that reads them breaks.
			'estimated_count'                  => $known['known_count'],
			'estimated_average_ex_vat_minor'   => $known['average_minor'],
			'estimated_median_ex_vat_minor'    => $known['median_minor'],
			'won_value_per_lead'               => $perLead,
			'won_value_total_ex_vat_minor'     => $wonValueTotal,
			'won_value_total_minor'            => $wonValueTotalIncl,
			'won_value_from_invoice_count'     => $tierCounts['invoice'],
			'won_value_from_quote_count'       => $tierCounts['quote'],
			'won_value_from_job_count'         => $tierCounts['job'],
			'won_value_from_estimate_count'    => $tierCounts['estimate'],
			'won_value_without_source_count'   => $tierCounts['none'],
		);
	}

	/**
	 * Invoices issued in the period that cannot be traced to any won enquiry.
	 *
	 * All three routes count: an invoice tied to an enquiry that was lost, or
	 * is still open, traces to no won enquiry just as surely as one tied to
	 * nothing at all.
	 *
	 * Not a rounding error to hide: every customer is supposed to have come
	 * from an enquiry, so a number above zero here means enquiries that were
	 * never marked won, and the average above is then built on less than the
	 * whole picture. The screen says so rather than quietly averaging what is
	 * left.
	 */
	private function invoicesWithoutWonLead( string $start, string $end, string $notCredited ): int {
		global $wpdb;

		$sql = "SELECT COUNT(*)
			 FROM {$wpdb->prefix}nimble_ltc_invoices i
			 LEFT JOIN {$wpdb->prefix}nimble_ltc_jobs j ON j.id=i.job_id AND j.company_id=1
			 WHERE i.company_id=1 AND i.status IN ('finalized','booked','sent','paid')
			   AND i.subtotal_minor>=0
			   AND COALESCE(i.booked_at,i.created_at) BETWEEN %s AND %s
			   AND NOT EXISTS (
			     SELECT 1 FROM {$wpdb->prefix}nimble_ltc_leads l
			     WHERE l.company_id=1 AND l.status='won' AND l.won_at IS NOT NULL
			       AND (l.id=i.lead_id OR l.id=j.lead_id OR l.contact_id=i.contact_id)
			   )" . $notCredited . FiguresScope::clause( 'i' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from $wpdb->prefix; $notCredited is a list of integer row ids built in CreditedInvoices.
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $start, $end ) );
	}

	/**
	 * The won enquiry an invoice without its own belongs to.
	 *
	 * The one won most recently before the invoice was issued: work invoiced
	 * after a second job was won belongs to that second job. A customer with a
	 * single won enquiry - the ordinary case - collects everything, which is
	 * the whole point. An invoice older than the customer's first win falls
	 * back to that first one rather than disappearing.
	 *
	 * @param list<array{id:int,won_at:string}> $won Ordered by won_at, ascending.
	 */
	/*
	 * Reglen selv ligger i LeadAttribution, fordi diagnostikken skal kunne give
	 * det samme svar som rapporten. To kopier ville kunne drive fra hinanden,
	 * og et diagnoseværktøj, der forklarer noget andet end det tal det
	 * forklarer, er værre end intet.
	 */
	private function leadForInvoice( array $won, string $documentAt ): int {
		return LeadAttribution::leadForDocument( $won, $documentAt );
	}

	/**
	 * How many enquiries arrive, as a rate.
	 *
	 * Counting months that contain enquiries and dividing by that would drop
	 * the quiet months out of the denominator and overstate the rate exactly
	 * when knowing it was quiet matters most. Dividing the period's own length
	 * keeps empty stretches in, and makes a period that stops mid-month count
	 * as the part-month it is.
	 *
	 * @return array<string,mixed>
	 */
	/**
	 * Every week since the first enquiry, newest first.
	 *
	 * Deliberately outside the report's period. The months above answer "how
	 * did the period go"; this answers "how have the weeks been going", and
	 * that question is not about a date range somebody picked from a dropdown -
	 * it is about week after week, all the way back to when there was first
	 * something to count.
	 *
	 * The weeks are ISO weeks: Monday to Sunday, which is the week everyone
	 * here means when they say "this week". MySQL's YEARWEEK(...,3) is the same
	 * definition, so the bucketing and the labels cannot drift apart - not even
	 * across the turn of the year, where 1 January 2027 belongs to week 53 of
	 * 2026.
	 *
	 * @return array<string,mixed>
	 */
	/**
	 * The weekly counts, inside the period the report is for.
	 *
	 * This used to take no arguments at all: it ran from the first enquiry ever
	 * to today, whatever period had been chosen. A report headed with twelve
	 * months then showed ten weeks underneath it, and the two were not even
	 * approximations of each other.
	 *
	 * The window is the report period, trimmed at the front to the first enquiry
	 * - months before the installation existed are not quiet weeks - and at the
	 * back to today, since weeks that have not happened are not data. Both ends
	 * are returned so the label can say which window this is.
	 */
	private function enquiryWeeks( string $from, string $to ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'nimble_ltc_leads';

		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT YEARWEEK(' . self::RECEIVED_AT . ',3) yw, COUNT(*) count FROM %i WHERE company_id=1' . SalesScope::leadClause() . FiguresScope::clause() . ' GROUP BY yw', $table ),
			ARRAY_A
		) ?: array();

		$counts = array();
		foreach ( $rows as $row ) {
			$counts[ (int) $row['yw'] ] = (int) $row['count'];
		}

		$firstLead = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(' . self::RECEIVED_AT . ') FROM %i WHERE company_id=1' . SalesScope::leadClause() . FiguresScope::clause(), $table ) );
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}/', $firstLead ) ) {
			return array( 'weeks' => array(), 'truncated' => false, 'total_weeks' => 0, 'average' => null, 'median' => null, 'complete' => 0, 'from' => '', 'to' => '' );
		}

		$today  = gmdate( 'Y-m-d' );
		$firstDay = substr( $firstLead, 0, 10 );
		$windowFrom = $firstDay > $from ? $firstDay : $from;
		$windowTo   = $to < $today ? $to : $today;
		if ( $windowTo < $windowFrom ) {
			return array( 'weeks' => array(), 'truncated' => false, 'total_weeks' => 0, 'average' => null, 'median' => null, 'complete' => 0, 'from' => $windowFrom, 'to' => $windowTo );
		}
		$cursor = \DateTimeImmutable::createFromFormat( '!Y-m-d', $windowFrom );
		$last   = \DateTimeImmutable::createFromFormat( '!Y-m-d', $windowTo );
		if ( ! $cursor instanceof \DateTimeImmutable || ! $last instanceof \DateTimeImmutable ) {
			return array( 'weeks' => array(), 'truncated' => false, 'total_weeks' => 0, 'average' => null, 'median' => null, 'complete' => 0, 'from' => '', 'to' => '' );
		}

		$weeks  = array();
		$cursor = $cursor->modify( 'monday this week' );
		// Five years of weeks is more than any screen can use, and it keeps a
		// clock skewed far into the future from building a list without end.
		for ( $guard = 0; $guard < 260 && $cursor <= $last; $guard++ ) {
			$monday = $cursor->format( 'Y-m-d' );
			$sunday = $cursor->modify( '+6 days' )->format( 'Y-m-d' );
			$weeks[] = array(
				'week'  => $cursor->format( 'o-\WW' ),
				'start' => $monday,
				'end'   => $sunday,
				'count' => $counts[ self::weekKey( $cursor ) ] ?? 0,
				// The week in progress is always short. Left unmarked it would
				// make itself the quietest week on record every Monday morning.
				'complete' => $sunday < $today,
				'current'  => $monday <= $today && $today <= $sunday,
			);
			$cursor = $cursor->modify( '+7 days' );
		}

		$finished = array();
		foreach ( $weeks as $week ) {
			if ( $week['complete'] ) {
				$finished[] = (int) $week['count'];
			}
		}
		sort( $finished );

		return array(
			'weeks'       => array_reverse( $weeks ),
			'truncated'   => 260 === count( $weeks ),
			'total_weeks' => count( $weeks ),
			'average'     => $finished !== array() ? round( array_sum( $finished ) / count( $finished ), 1 ) : null,
			'median'      => $this->median( $finished ),
			'complete'    => count( $finished ),
			'from'        => $windowFrom,
			'to'          => $windowTo,
		);
	}

	/** The key MySQL's YEARWEEK(...,3) produces for the week a date falls in. */
	private static function weekKey( \DateTimeImmutable $date ): int {
		return (int) ( $date->format( 'o' ) . str_pad( $date->format( 'W' ), 2, '0', STR_PAD_LEFT ) );
	}

	private function enquiryRate( string $from, string $to, string $start, string $end ): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT DATE_FORMAT(" . self::RECEIVED_AT . ",'%%Y-%%m') month,COUNT(*) count FROM %i WHERE company_id=1 AND " . self::RECEIVED_AT . " BETWEEN %s AND %s" . SalesScope::leadClause() . FiguresScope::clause() . ' GROUP BY month', $wpdb->prefix . 'nimble_ltc_leads', $start, $end ), ARRAY_A ) ?: array();
		$counts = array();
		foreach ( $rows as $row ) { $counts[ (string) $row['month'] ] = (int) $row['count']; }

		/*
		 * Nothing existed before the first enquiry, so the months before it are
		 * not quiet months - they are months this installation was not there
		 * for. Counted, they would both fill the chart with empty bars and
		 * divide the rate by a stretch of time that never had a chance to
		 * produce anything: nine such months turn eleven enquiries a month into
		 * three.
		 */
		$firstLead = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(' . self::RECEIVED_AT . ') FROM %i WHERE company_id=1' . SalesScope::leadClause() . FiguresScope::clause(), $wpdb->prefix . 'nimble_ltc_leads' ) );
		$firstDay  = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}/', $firstLead ) ? substr( $firstLead, 0, 10 ) : '';
		$clamped   = '' !== $firstDay && $firstDay > $from;
		$effectiveFrom = $clamped ? $firstDay : $from;

		/*
		 * And the same at the other end. A period that runs to 31 December is
		 * the normal way to ask for "this year", but the months that have not
		 * happened yet are not quiet months - they are months nobody has had a
		 * chance to be busy in. Counted, they make themselves the quietest
		 * month on record and divide the rate by time that has not passed:
		 * 48 enquiries over nine months is 9,1 a month, over twelve it is 4.
		 *
		 * The week list has always trimmed its back end to today. This is the
		 * same rule, applied where it was missing.
		 */
		$today       = gmdate( 'Y-m-d' );
		$periodTo    = substr( $to, 0, 10 );
		$effectiveTo = $periodTo < $today ? $periodTo : $today;
		$aheadOfTime = $effectiveTo < $periodTo;

		$days = ReportMath::inclusiveDays( $effectiveFrom, $effectiveTo );
		$total = array_sum( $counts );
		$active = ReportMath::rate( $total, $days );
		/*
		 * Both bases are computed and both are sent. The report leads with the
		 * active one, because dividing by months the installation did not exist
		 * in is misleading in its own direction - but a rate whose basis is not
		 * stated is the actual fault here, so the chosen period travels with
		 * the number and the label says which it is.
		 */
		$whole  = ReportMath::rate( $total, ReportMath::inclusiveDays( $from, $effectiveTo ) );

		$months = array();
		$complete = array();
		// The ! resets the time part. Without it both objects carry the current
		// wall clock, and whether a single-month period produces its one bar
		// then depends on which of the two was constructed first.
		$cursor = \DateTimeImmutable::createFromFormat( '!Y-m-d', $effectiveFrom );
		$last   = \DateTimeImmutable::createFromFormat( '!Y-m-d', $effectiveTo );
		if ( $cursor instanceof \DateTimeImmutable && $last instanceof \DateTimeImmutable ) {
			$cursor = $cursor->modify( 'first day of this month' );
			for ( $guard = 0; $guard < 600 && $cursor <= $last; $guard++ ) {
				$key      = $cursor->format( 'Y-m' );
				$count    = $counts[ $key ] ?? 0;
				// Complete when the period covers the month from its first day
				// to its last: a half month at either end would otherwise make
				// itself the quietest month on record.
				$isWhole  = $cursor->format( 'Y-m-d' ) >= $effectiveFrom
					&& $cursor->modify( 'last day of this month' )->format( 'Y-m-d' ) <= $effectiveTo;
				$months[] = array( 'month'=>$key, 'count'=>$count, 'complete'=>$isWhole );
				if ( $isWhole ) { $complete[] = $count; }
				$cursor = $cursor->modify( '+1 month' );
			}
		}

		sort( $complete );
		$busiest = null; $quietest = null;
		foreach ( $months as $month ) {
			if ( ! $month['complete'] ) { continue; }
			if ( null === $busiest || $month['count'] > $busiest['count'] ) { $busiest = $month; }
			if ( null === $quietest || $month['count'] < $quietest['count'] ) { $quietest = $month; }
		}

		return array(
			'leads'           => $total,
			'days'            => $days,
			'from'            => $effectiveFrom,
			'clamped'         => $clamped,
			// True when the chosen period runs past today and the back end was
			// trimmed, so the note under the figures can say so.
			'ahead_of_time'   => $aheadOfTime,
			'to'              => $effectiveTo,
			/*
			 * A rate needs something to be a rate of. Three days of enquiries
			 * multiplied up to a month is arithmetic, not information, so the
			 * screen is told when the period is too short to say anything
			 * rather than being handed a confident-looking number.
			 */
			'reliable'        => $active['reliable'],
			'per_month'       => $active['per_month'],
			'per_week'        => $active['per_week'],
			// Which window the headline rate is for, so the label can say it.
			'basis'           => $clamped ? 'active' : 'period',
			'basis_from'      => $effectiveFrom,
			'basis_to'        => $effectiveTo,
			// The same count over the whole period the user asked for.
			'period_from'     => $from,
			'period_to'       => $effectiveTo,
			'period_days'     => $whole['days'],
			'period_per_month'=> $whole['per_month'],
			'period_per_week' => $whole['per_week'],
			'period_reliable' => $whole['reliable'],
			'months'          => $months,
			'complete_months' => count( $complete ),
			'median'          => $complete === array() ? 0.0 : round( $this->median( $complete ), 1 ),
			'busiest'         => $busiest,
			'quietest'        => $quietest,
		);
	}

	/** @param list<int> $sorted Ascending. */
	private function median( array $sorted ): float {
		$count = count( $sorted );
		if ( 0 === $count ) { return 0.0; }
		$middle = intdiv( $count, 2 );

		return 0 === $count % 2 ? ( $sorted[ $middle - 1 ] + $sorted[ $middle ] ) / 2 : (float) $sorted[ $middle ];
	}

	private function daysBetween(string $from,string $to):int{if(!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/',$from)||!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/',$to)){return -1;}$a=strtotime($from.' 12:00:00 UTC');$b=strtotime($to.' 12:00:00 UTC');return($a===false||$b===false)?-1:(int)round(($b-$a)/86400);}
	private function secondsBetween(string $from,string $to):int{$a=strtotime($from.' UTC');$b=strtotime($to.' UTC');return($a===false||$b===false)?-1:max(-1,$b-$a);}
	private function date(string $value,string $fallback):string{$d=\DateTime::createFromFormat('Y-m-d',$value);return$d&&$d->format('Y-m-d')===$value?$value:$fallback;}
	/** @param array<int,array<string,mixed>> $rows @return array<string,mixed> */
	private function summarize(array $rows):array{$by=array();$total=0;$netTotal=0;foreach($rows as $r){$amount=(int)($r['total']??0);$subtotal=(int)($r['subtotal']??0);$by[(string)$r['status']]=array('count'=>(int)$r['count'],'total_minor'=>$amount,'subtotal_minor'=>$subtotal);$total+=$amount;$netTotal+=$subtotal;}return array('by_status'=>$by,'total_minor'=>$total,'subtotal_minor'=>$netTotal);}

	/**
	 * What the jobs that have not been invoiced are worth.
	 *
	 * The rule across this product: what has actually been realised always
	 * wins. The moment a job carries an invoice, the invoice IS the value of
	 * that job - the budget was a guess made beforehand and stops counting,
	 * whether it was higher or lower. Nothing is carried over, and no
	 * "remaining" figure is reported beside it.
	 *
	 * So this is only the budget on jobs with no invoice at all. Together with
	 * the invoiced total it covers every job exactly once, and the two can
	 * never count the same work twice.
	 *
	 * Credit notes are taken off the invoiced side through the same exclusion
	 * the rest of this report uses - an invoice cancelled in full leaves the
	 * job uninvoiced again, and its budget comes back into the figure. A
	 * customer marked as not counting is kept out by FiguresScope.
	 *
	 * @return array{expected_ex_vat_minor:int,expected_count:int}
	 */
	private function jobValue( string $notCredited ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			"SELECT j.id, j.budget_minor,
			        COALESCE((SELECT COUNT(*) FROM {$wpdb->prefix}nimble_ltc_invoices i
			                  WHERE i.company_id=j.company_id AND i.job_id=j.id
			                    AND i.status IN ('sent','paid')" . $notCredited . "), 0) AS invoice_count
			 FROM {$wpdb->prefix}nimble_ltc_jobs j
			 WHERE j.company_id=1 AND j.status NOT IN ('cancelled')" . FiguresScope::clause( 'j' ),
			ARRAY_A
		);

		$expected = 0; $expectedCount = 0;
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( (int) ( $row['invoice_count'] ?? 0 ) > 0 ) {
				continue;
			}
			$budget = (int) ( $row['budget_minor'] ?? 0 );
			if ( $budget > 0 ) { $expected += $budget; ++$expectedCount; }
		}

		return array(
			'expected_ex_vat_minor' => $expected,
			'expected_count'        => $expectedCount,
		);
	}
}
