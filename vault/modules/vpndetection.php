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
 * This file: VPNDetection module (last modified: 2026.12.14).
 *
 * False positive risk (an approximate, rough estimate only): « [x]Low [ ]Medium [ ]High »
 */

/** Safety. */
if (!isset($this->CIDRAM['ModuleResCache'])) {
    $this->CIDRAM['ModuleResCache'] = [];
}

/** Initialise VPNDetection module information. */
$this->CIDRAM['VPNDetectionConfig'] = [
    'blocked_asns' => \array_flip(\preg_split('~[\s,]~', $this->Configuration['vpndetection']['blocked_asns'], -1, \PREG_SPLIT_NO_EMPTY)),
    'whitelisted_asns' => \array_flip(\preg_split('~[\s,]~', $this->Configuration['vpndetection']['whitelisted_asns'], -1, \PREG_SPLIT_NO_EMPTY)),
    'blocked_ccs' => \array_flip(\preg_split('~[\s,]~', $this->Configuration['vpndetection']['blocked_ccs'], -1, \PREG_SPLIT_NO_EMPTY)),
    'whitelisted_ccs' => \array_flip(\preg_split('~[\s,]~', $this->Configuration['vpndetection']['whitelisted_ccs'], -1, \PREG_SPLIT_NO_EMPTY))
];

/** Defining as closure for later recall (no params; no return value). */
$this->CIDRAM['ModuleResCache'][$Module] = function () {
    /** Guard. */
    if (empty($this->BlockInfo['IPAddr'])) {
        return;
    }

    $InCache = false;
    $DoOpt = false;

    /** Check whether the lookup limit has been exceeded. */
    if (!isset($this->CIDRAM['VPNDetection-429'])) {
        $this->CIDRAM['VPNDetection-429'] = $this->Cache->getEntry('VPNDetection-429') ? true : false;
    }

    /**
     * Only execute if the IP is valid, if not from a private or reserved
     * range, and if the lookup limit hasn't already been exceeded (reduces
     * superfluous lookups).
     */
    if ($this->CIDRAM['VPNDetection-429'] || \filter_var($this->BlockInfo['IPAddr'], \FILTER_VALIDATE_IP, \FILTER_FLAG_NO_PRIV_RANGE | \FILTER_FLAG_NO_RES_RANGE) === false) {
        return;
    }

    $BlockLookup = ($this->Configuration['vpndetection']['lookup_strategy'] !== 1 && !$this->isSensitive(\preg_replace('/\s/', '', \strtolower($this->BlockInfo['rURI']))));

    /** VPN flags can differ between addresses in one block, so results are cached per address. */
    $ToCheck = $this->BlockInfo['IPAddr'];

    /** Check whether we've already performed a lookup for this origin. */
    if (!isset($this->CIDRAM['VPNDetection-' . $ToCheck])) {
        $Try = $this->Cache->getEntry('VPNDetection-' . $ToCheck);
        if ($Try !== false) {
            $this->CIDRAM['VPNDetection-' . $ToCheck] = $Try;
            $InCache = true;
        }
    } else {
        $InCache = true;
    }

    /** Prepare to perform a new lookup if none for this origin have been cached yet. */
    if (!$InCache && !$BlockLookup) {
        $Headers = ['Accept: application/json'];
        if ($this->Configuration['vpndetection']['api_key'] !== '') {
            $Headers[] = 'Authorization: Bearer ' . $this->Configuration['vpndetection']['api_key'];
        }
        $Lookup = $this->Request->request(
            'https://api.vpndetection.io/' . \urlencode($this->BlockInfo['IPAddr']),
            [],
            $this->Configuration['vpndetection']['timeout_limit'],
            $Headers
        );

        if ($this->Request->MostRecentStatusCode !== 200) {
            /** Lookup limit has been exceeded, or the API key was refused. */
            $this->Cache->setEntry('VPNDetection-429', true, $this->Configuration['vpndetection']['timeout_rl']->getAsSeconds());
            $this->CIDRAM['VPNDetection-429'] = true;
            return;
        }

        $Lookup = \json_decode($Lookup, true);
        $Entry = ['ASN' => 0, 'CC' => 'XX', 'Flags' => []];

        if (\is_array($Lookup) && isset($Lookup['ip'])) {
            if (isset($Lookup['location']['country']) && \is_string($Lookup['location']['country']) && $Lookup['location']['country'] !== '') {
                $Entry['CC'] = $Lookup['location']['country'];
            }
            if (isset($Lookup['asn']['asn']) && \is_int($Lookup['asn']['asn'])) {
                $Entry['ASN'] = $Lookup['asn']['asn'];
            }

            /**
             * Without an API key, is_vpn is only answered for the first few
             * lookups of a day. When absent, it's unknown (never "not a VPN"),
             * so the result is cached only briefly and looked up again later.
             */
            foreach (['is_vpn', 'is_tor', 'is_relay', 'is_hosting'] as $Flag) {
                if (isset($Lookup[$Flag]) && \is_bool($Lookup[$Flag])) {
                    $Entry['Flags'][$Flag] = $Lookup[$Flag];
                }
            }
            $Expiry = isset($Entry['Flags']['is_vpn']) ? $this->Configuration['vpndetection']['expire_good']->getAsSeconds() : $this->Configuration['vpndetection']['expire_bad']->getAsSeconds();
        } else {
            $Expiry = $this->Configuration['vpndetection']['expire_bad']->getAsSeconds();
        }

        $this->Cache->setEntry('VPNDetection-' . $ToCheck, $Entry, $Expiry);
        $this->CIDRAM['VPNDetection-' . $ToCheck] = $Entry;
        $InCache = true;
    }

    if (!$InCache || !\is_array($this->CIDRAM['VPNDetection-' . $ToCheck])) {
        return;
    }
    $Entry = $this->CIDRAM['VPNDetection-' . $ToCheck];

    /** Act based on ASN. */
    if (!empty($Entry['ASN'])) {
        /** Populate ASN lookup information. */
        if ($Entry['ASN'] > 0) {
            $this->BlockInfo['ASNLookup'] = $Entry['ASN'];
        }

        /** Origin is whitelisted. */
        if (isset($this->CIDRAM['VPNDetectionConfig']['whitelisted_asns'][$Entry['ASN']])) {
            $this->ZeroOutBlockInfo(true);
            return;
        }

        /** Origin is blocked. */
        if (isset($this->CIDRAM['VPNDetectionConfig']['blocked_asns'][$Entry['ASN']])) {
            $this->BlockInfo['ReasonMessage'] = $this->L10N->getString('ReasonMessage.Generic');
            if (!empty($this->BlockInfo['WhyReason'])) {
                $this->BlockInfo['WhyReason'] .= ', ';
            }
            $this->BlockInfo['WhyReason'] .= \sprintf('%s (VPNDetection, "%d")', $this->L10N->getString('Short.Generic'), $Entry['ASN']);
            if (!empty($this->BlockInfo['Signatures'])) {
                $this->BlockInfo['Signatures'] .= ', ';
            }
            $this->BlockInfo['Signatures'] .= $ToCheck;
            $this->BlockInfo['SignatureCount']++;
            $DoOpt = true;
        }
    }

    /** Act based on CC. */
    if (!empty($Entry['CC'])) {
        /** Populate country code lookup information. */
        if ($Entry['CC'] !== 'XX') {
            $this->BlockInfo['CCLookup'] = $Entry['CC'];
        }

        /** Origin is whitelisted. */
        if (isset($this->CIDRAM['VPNDetectionConfig']['whitelisted_ccs'][$Entry['CC']])) {
            $this->ZeroOutBlockInfo(true);
            return;
        }

        /** Origin is blocked. */
        if (isset($this->CIDRAM['VPNDetectionConfig']['blocked_ccs'][$Entry['CC']])) {
            $this->BlockInfo['ReasonMessage'] = \sprintf(
                $this->L10N->getString('why_no_access_allowed_from'),
                $Entry['CC']
            );
            if (!empty($this->BlockInfo['WhyReason'])) {
                $this->BlockInfo['WhyReason'] .= ', ';
            }
            $this->BlockInfo['WhyReason'] .= \sprintf('CC (VPNDetection, "%s")', $Entry['CC']);
            if (!empty($this->BlockInfo['Signatures'])) {
                $this->BlockInfo['Signatures'] .= ', ';
            }
            $this->BlockInfo['Signatures'] .= $ToCheck;
            $this->BlockInfo['SignatureCount']++;
            $DoOpt = true;
        }
    }

    /** Profiling, and acting on the flags. */
    $Flags = [
        'is_vpn' => ['VPNs here', 'block_vpn', 'VPN'],
        'is_tor' => ['Tor endpoints here', 'block_tor', 'Tor'],
        'is_relay' => ['Private relay', 'block_relay', 'Private relay'],
        'is_hosting' => ['Webhosting', 'block_hosting', 'Hosting']
    ];
    foreach ($Flags as $Flag => $Details) {
        if (empty($Entry['Flags'][$Flag])) {
            continue;
        }
        $this->addProfileEntry($Details[0], 'VPNDetection module');
        if (!$this->Configuration['vpndetection'][$Details[1]]) {
            continue;
        }
        $this->BlockInfo['ReasonMessage'] = $this->L10N->getString('ReasonMessage.Generic');
        if (!empty($this->BlockInfo['WhyReason'])) {
            $this->BlockInfo['WhyReason'] .= ', ';
        }
        $this->BlockInfo['WhyReason'] .= \sprintf('%s (VPNDetection, "%s")', $this->L10N->getString('Short.Generic'), $Details[2]);
        if (!empty($this->BlockInfo['Signatures'])) {
            $this->BlockInfo['Signatures'] .= ', ';
        }
        $this->BlockInfo['Signatures'] .= $ToCheck;
        $this->BlockInfo['SignatureCount']++;
        $DoOpt = true;
    }

    /** Fetch options. */
    if ($DoOpt) {
        $this->enactOptions('', \array_flip(\explode("\n", $this->Configuration['vpndetection']['options'])));
    }
};

/** Execute closure. */
$this->CIDRAM['ModuleResCache'][$Module]();
