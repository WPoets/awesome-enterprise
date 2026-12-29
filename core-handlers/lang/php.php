<?php
namespace aw2\php;


\aw2_library::add_service('php','PHP Library',['namespace'=>__NAMESPACE__]);

function unhandled($atts,$content=null,$shortcode = array()){
	if(\aw2_library::pre_actions('all',$atts,$content)==false)return;
	$pieces=$shortcode['tags'];
	if(count($pieces)!=2)return 'error:You must have exactly two parts to the php shortcode';
	$fname=$pieces[1];
	
	$parameters = array();
	$i=1;
	$found=true;
	while ($found==true) {
		$pname='p' . strval($i);
		if(isset($atts[$pname])){
			array_push($parameters,$atts[$pname]);
			unset($atts[$pname]);
			$i++;
		}
		else{
			$found=false;
		}
	}	

	$return_value=call_user_func_array($fname, $parameters);	
	$return_value=\aw2_library::post_actions('all',$return_value,$atts);
	return $return_value;

}

\aw2_library::add_service('php.site_url','Return the site url constant',['namespace'=>__NAMESPACE__]);

function site_url($atts,$content=null,$shortcode = array()){
	if(\aw2_library::pre_actions('all',$atts,$content)==false)return;
	$return_value=SITE_URL;
	$return_value=\aw2_library::post_actions('all',$return_value,$atts);
	return $return_value;	
}


\aw2_library::add_service('php.die','Return the site url constant',['func'=>'_die','namespace'=>__NAMESPACE__]);

function _die($atts,$content='No Message',$shortcode = array()){
	extract(\aw2_library::shortcode_atts( array(
	'msg'=>'No Message'
	), $atts) );
	
	die($msg . $content);
}

\aw2_library::add_service('php.attachment_url_to_postid','Resolve attachment ID from a URL string or DGB media array/object',['namespace'=>__NAMESPACE__]);

/**
 * Resolve an attachment post ID from a URL string or normalized DGB media object/array.
 *
 * Prevents PHP 8+ TypeError in WordPress attachment_url_to_postid() -> parse_url()
 * when legacy block templates pass an image attribute normalized to ['id' => ..., 'url' => ...].
 */
function attachment_url_to_postid($atts,$content=null,$shortcode = array()){
	if(\aw2_library::pre_actions('all',$atts,$content)==false)return;

	$input = null;
	if(array_key_exists('p1', $atts)){
		$input = $atts['p1'];
		unset($atts['p1']);
	} elseif(array_key_exists('main', $atts)){
		$input = $atts['main'];
		unset($atts['main']);
	}

	$return_value = 0;

	if(is_array($input)){
		if(!empty($input['id']) && is_numeric($input['id'])){
			$return_value = (int) $input['id'];
		} elseif(!empty($input['url']) && is_string($input['url']) && function_exists('attachment_url_to_postid')){
			$return_value = \attachment_url_to_postid($input['url']);
		}
	} elseif(is_object($input)){
		if(!empty($input->id) && is_numeric($input->id)){
			$return_value = (int) $input->id;
		} elseif(!empty($input->url) && is_string($input->url) && function_exists('attachment_url_to_postid')){
			$return_value = \attachment_url_to_postid($input->url);
		}
	} elseif((is_string($input) || is_int($input) || is_float($input)) && (string) $input !== '' && function_exists('attachment_url_to_postid')){
		$return_value = \attachment_url_to_postid((string) $input);
	}

	$return_value = \aw2_library::post_actions('all', $return_value, $atts);
	return $return_value;
}
