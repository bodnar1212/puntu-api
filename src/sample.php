<?php

/************************************
Comments on Class COREhubSRSapi:
+ Connection to  via curl
+ uses HTTP POST to send request to SRS API
*************************************/
class COREhubSRSapi{

	public $id;
	public $atp;
	public $request;
	public $verbose = 0;
	public $production = false;
	public $client_name = '';
	public $url = 'https://cpp-eval.corenic.net/coregw/request';
	public $timeout = 120;

	function __construct($id,$atp,$client_name='',$production = false)
	{
		if (!preg_match("/^CORE-[0-9]{2,25}$/i",$id))
		{	throw new Exception( "Invalid Core Member ID given to SRS" );   }

		$this->client_name = $client_name;

		$this->id = rawurlencode($id);
		$this->atp = rawurlencode($atp);

		$this->production = $production;
	}

	function send($request)
	{
		if( stripos( $request, 'core.member.id:' ) === false )
		{
			$request .= "\r\ncore.member.id: ".$this->id;
		}

		if( stripos( $request, 'payload.version:' ) === false )
		{
			$request .= "\r\npayload.version: 2.0";
		}

		//Trimming lines
		$request = preg_replace('/^\s+|\s+$/m', '', $request);


		if( $this->production === true )
		{	$this->url = 'https://cpp.corenic.net/coregw/request';	}
		else
		{	$this->url = 'https://cpp-eval.corenic.net/coregw/request';	}

		if( stripos( $request, "transaction.id" ) === false )
		{
			$request .= "\r\ntransaction.id: ".$this->client_name.'-'.$this->id.'-'.uniqid();
		}

		if( $this->verbose > 1 )
		{
			echo '<pre>'.var_export($request,true).'</pre>';
		}

		$this->request = rawurlencode($request);



		$params = "action=execute&id=".$this->id;

		$params .= "&atp=".$this->atp;

		$params .= "&_charset_=utf-8";

		$params .= "&request=".$this->request;


		$user_agent = "Mozilla/4.0 (compatible; MSIE 5.01; Windows NT 5.0)";

		$ch = curl_init($this->url);

		$headers = array(
			'Accept: text/plain;charset=utf-8'
			,'Connection: close'
		);


		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		curl_setopt($ch, CURLOPT_VERBOSE, $this->verbose);
		curl_setopt($ch, CURLOPT_POST, 1);
		curl_setopt($ch, CURLOPT_POSTFIELDS, $params);
		curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
		curl_setopt($ch, CURLOPT_USERAGENT, $user_agent);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, FALSE);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT ,$this->timeout);
		curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);

		$result = curl_exec($ch);
		$rc = curl_errno($ch);
		curl_close($ch);


		if($rc == 0)
		{
			return $result;
		}
		else
		{
			return curl_error($rc);
		}
	}
}


$COREhubSRSapiObject = new COREhubSRSapi(
	'CORE-703'
	,'728917'  // Set this at https://cpng-eval.corenic.net/#/client/edit/703
	,'Client-703-01'
	,false  // eval environment
);

$COREhubSRSapiObject->verbose = 1;



$srs_result = $COREhubSRSapiObject->send(
'request.type: domain.check
registry.id: .com
domain.1.name: test-7456538636453589435634.com'
);


echo var_export($srs_result, true) . "\n";
