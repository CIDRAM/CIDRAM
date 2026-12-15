<?php
/**
 * This file is a part of the CIDRAM package.
 * Homepage: https://cidram.github.io/
 *
 * CIDRAM COPYRIGHT 2016 and beyond by Caleb Mazalevskis (Maikuolan).
 *
 * License: GNU/GPLv2
 * @see LICENSE.txt
 *
 * This file: IP2Location.io module (last modified: 2026.12.15).
 *
 * False positive risk (an approximate, rough estimate only): « [x]Low [ ]Medium [ ]High »
 */

/** Safety. */
if (!isset($this->CIDRAM['ModuleResCache'])) {
    $this->CIDRAM['ModuleResCache'] = [];
}

/** Initialise IP2Location.io module information. */
$this->CIDRAM['IP2LocationIOConfig'] = [
    'blocked_asns' => \array_flip(\preg_split('~[\s,]~', $this->Configuration['ip2locationio']['blocked_asns'], -1, \PREG_SPLIT_NO_EMPTY)),
    'whitelisted_asns' => \array_flip(\preg_split('~[\s,]~', $this->Configuration['ip2locationio']['whitelisted_asns'], -1, \PREG_SPLIT_NO_EMPTY)),
    'blocked_ccs' => \array_flip(\preg_split('~[\s,]~', $this->Configuration['ip2locationio']['blocked_ccs'], -1, \PREG_SPLIT_NO_EMPTY)),
    'whitelisted_ccs' => \array_flip(\preg_split('~[\s,]~', $this->Configuration['ip2locationio']['whitelisted_ccs'], -1, \PREG_SPLIT_NO_EMPTY))
];

/** Defining as closure for later recall (no params; no return value). */
$this->CIDRAM['ModuleResCache'][$Module] = function () {
    /** Guard. */
    if (empty($this->BlockInfo['IPAddr'])) {
        return;
    }

    $DoOpt = false;

    /** Check whether the lookup limit has been exceeded (or the API refused the request). */
    if (!isset($this->CIDRAM['IP2LocationIO-429'])) {
        $this->CIDRAM['IP2LocationIO-429'] = $this->Cache->getEntry('IP2LocationIO-429') ? true : false;
    }

    /**
     * Only execute if the IP is valid and not from a private or reserved range.
     * Cached results can still be used when the lookup limit has been exceeded.
     */
    if (\filter_var($this->BlockInfo['IPAddr'], \FILTER_VALIDATE_IP, \FILTER_FLAG_NO_PRIV_RANGE | \FILTER_FLAG_NO_RES_RANGE) === false) {
        return;
    }

    /** Whether new lookups are allowed for this request. */
    $AllowLookup = (
        !$this->CIDRAM['IP2LocationIO-429'] &&
        ($this->Configuration['ip2locationio']['lookup_strategy'] === 1 || $this->isSensitive(\preg_replace('/\s/', '', \strtolower($this->BlockInfo['rURI']))))
    );

    /** Results are cached per IP address, because proxy flags apply to individual addresses. */
    $CacheKey = 'IP2LocationIO-' . $this->BlockInfo['IPAddr'];

    /** Check whether we've already performed a lookup for this origin. */
    if (!isset($this->CIDRAM[$CacheKey])) {
        $Try = $this->Cache->getEntry($CacheKey);
        if (\is_array($Try)) {
            $this->CIDRAM[$CacheKey] = $Try;
        }
    }

    /** Prepare to perform a new lookup if none for this origin have been cached yet. */
    if (!isset($this->CIDRAM[$CacheKey]) && $AllowLookup) {
        /** The API key (when configured) is sent as a bearer token, which keeps it out of URLs and logs. */
        $Headers = ['Accept: application/json'];
        if ($this->Configuration['ip2locationio']['api_key'] !== '') {
            $Headers[] = 'Authorization: Bearer ' . $this->Configuration['ip2locationio']['api_key'];
        }

        $Lookup = $this->Request->request(
            'https://api.ip2location.io/?ip=' . \urlencode($this->BlockInfo['IPAddr']) . '&format=json',
            [],
            $this->Configuration['ip2locationio']['timeout_limit'],
            $Headers
        );

        /**
         * Lookup limit has been exceeded (HTTP 429), the credits have run out
         * (HTTP 402), or the API key or origin was refused (HTTP 401 or 403).
         */
        if (\in_array($this->Request->MostRecentStatusCode, [401, 402, 403, 429], true)) {
            $this->Cache->setEntry('IP2LocationIO-429', true, $this->Configuration['ip2locationio']['timeout_rl']->getAsSeconds());
            $this->CIDRAM['IP2LocationIO-429'] = true;
            return;
        }

        /** Any other failure (error object, timeout, malformed response) fails open. */
        $Lookup = ($this->Request->MostRecentStatusCode === 200 && \substr($Lookup, 0, 1) === '{') ? \json_decode($Lookup, true) : false;
        $Valid = (\is_array($Lookup) && !isset($Lookup['error']) && isset($Lookup['country_code']));

        $Result = ['ASN' => 0, 'CC' => 'XX', 'Detailed' => false, 'Flags' => []];

        if ($Valid) {
            if (isset($Lookup['country_code']) && \is_string($Lookup['country_code']) && \preg_match('~^[A-Z]{2}$~', $Lookup['country_code'])) {
                $Result['CC'] = $Lookup['country_code'];
            }
            if (isset($Lookup['asn']) && \is_scalar($Lookup['asn']) && \preg_match('~^\d+$~', (string)$Lookup['asn'])) {
                $Result['ASN'] = (int)$Lookup['asn'];
            }

            /**
             * When the response includes the detailed proxy object (Security
             * plan), the individual flags are used. Otherwise, only the single
             * combined is_proxy flag is available.
             */
            if (isset($Lookup['proxy']) && \is_array($Lookup['proxy'])) {
                $Result['Detailed'] = true;
                $Result['Flags'] = [
                    'tor' => !empty($Lookup['proxy']['is_tor']),
                    'vpn' => !empty($Lookup['proxy']['is_vpn']),
                    'proxy' => !empty($Lookup['proxy']['is_public_proxy']) || !empty($Lookup['proxy']['is_web_proxy']),
                    'datacenter' => !empty($Lookup['proxy']['is_data_center']),
                    'residential' => !empty($Lookup['proxy']['is_residential_proxy'])
                ];
            } else {
                $Result['Flags'] = ['proxy' => !empty($Lookup['is_proxy'])];
            }
        }

        $this->Cache->setEntry($CacheKey, $Result, $this->Configuration['ip2locationio'][$Valid ? 'expire_good' : 'expire_bad']->getAsSeconds());
        $this->CIDRAM[$CacheKey] = $Result;
    }

    /** Nothing more to do without lookup results. */
    if (!isset($this->CIDRAM[$CacheKey])) {
        return;
    }

    $Data = $this->CIDRAM[$CacheKey];

    /** Act based on ASN. */
    if (!empty($Data['ASN'])) {
        /** Populate ASN lookup information. */
        $this->BlockInfo['ASNLookup'] = $Data['ASN'];

        /** Origin is whitelisted. */
        if (isset($this->CIDRAM['IP2LocationIOConfig']['whitelisted_asns'][$Data['ASN']])) {
            $this->ZeroOutBlockInfo(true);
            return;
        }

        /** Origin is blocked. */
        if (isset($this->CIDRAM['IP2LocationIOConfig']['blocked_asns'][$Data['ASN']])) {
            $this->BlockInfo['ReasonMessage'] = $this->L10N->getString('ReasonMessage.Generic');
            if (!empty($this->BlockInfo['WhyReason'])) {
                $this->BlockInfo['WhyReason'] .= ', ';
            }
            $this->BlockInfo['WhyReason'] .= \sprintf('%s (IP2Location.io, "%d")', $this->L10N->getString('Short.Generic'), $Data['ASN']);
            if (!empty($this->BlockInfo['Signatures'])) {
                $this->BlockInfo['Signatures'] .= ', ';
            }
            $this->BlockInfo['Signatures'] .= 'AS' . $Data['ASN'];
            $this->BlockInfo['SignatureCount']++;
            $DoOpt = true;
        }
    }

    /** Act based on CC. */
    if (!empty($Data['CC'])) {
        /** Populate country code lookup information. */
        if ($Data['CC'] !== 'XX') {
            $this->BlockInfo['CCLookup'] = $Data['CC'];
        }

        /** Origin is whitelisted. */
        if (isset($this->CIDRAM['IP2LocationIOConfig']['whitelisted_ccs'][$Data['CC']])) {
            $this->ZeroOutBlockInfo(true);
            return;
        }

        /** Origin is blocked. */
        if (isset($this->CIDRAM['IP2LocationIOConfig']['blocked_ccs'][$Data['CC']])) {
            $this->BlockInfo['ReasonMessage'] = \sprintf($this->L10N->getString('why_no_access_allowed_from'), $Data['CC']);
            if (!empty($this->BlockInfo['WhyReason'])) {
                $this->BlockInfo['WhyReason'] .= ', ';
            }
            $this->BlockInfo['WhyReason'] .= \sprintf('CC (IP2Location.io, "%s")', $Data['CC']);
            if (!empty($this->BlockInfo['Signatures'])) {
                $this->BlockInfo['Signatures'] .= ', ';
            }
            $this->BlockInfo['Signatures'] .= $Data['CC'];
            $this->BlockInfo['SignatureCount']++;
            $DoOpt = true;
        }
    }

    /** Requests with a verified identity (e.g., a search engine) are never blocked or profiled as proxies. */
    $Flags = $Data['Flags'] ?? [];
    if (!empty($Flags) && (!isset($this->BlockInfo['Verified']) || $this->BlockInfo['Verified'] === '')) {
        $Config = $this->Configuration['ip2locationio'];

        /** Tor exit nodes. */
        if (!empty($Flags['tor'])) {
            $this->addProfileEntry('Tor endpoints here', 'IP2Location.io module');
            if ($this->trigger($Config['block_tor'], 'Tor exit node (IP2Location.io)', $this->L10N->getString('why_tor_project_exit_node'))) {
                $DoOpt = true;
            }
        }

        /** Public proxies and web proxies (without the proxy object, this is the combined is_proxy flag). */
        if (!empty($Flags['proxy'])) {
            $this->addProfileEntry('Proxy', 'IP2Location.io module');
            if ($this->trigger($Config['block_proxy'], 'Proxy (IP2Location.io)', $this->L10N->getString('ReasonMessage.Proxy'))) {
                $DoOpt = true;
            }
        }

        /** VPNs. */
        if (!empty($Flags['vpn'])) {
            $this->addProfileEntry('VPNs here', 'IP2Location.io module');
            if ($this->trigger($Config['block_vpn'], 'VPN (IP2Location.io)', $this->L10N->getString('ReasonMessage.Proxy'))) {
                $DoOpt = true;
            }
        }

        /** Hosting providers, data centers, and content delivery networks. */
        if (!empty($Flags['datacenter'])) {
            $this->addProfileEntry('Webhosting', 'IP2Location.io module');
            if ($this->trigger($Config['block_data_center'], 'Data center (IP2Location.io)', $this->L10N->getString('ReasonMessage.Cloud'))) {
                $DoOpt = true;
            }
        }

        /** Residential proxies. */
        if (!empty($Flags['residential'])) {
            $this->addProfileEntry('Residential proxy', 'IP2Location.io module');
            if ($this->trigger($Config['block_residential'], 'Residential proxy (IP2Location.io)', $this->L10N->getString('ReasonMessage.Proxy'))) {
                $DoOpt = true;
            }
        }
    }

    /** Fetch options. */
    if ($DoOpt) {
        $this->enactOptions('', \array_flip(\explode("\n", $this->Configuration['ip2locationio']['options'])));
    }
};

/** Execute closure. */
$this->CIDRAM['ModuleResCache'][$Module]();
