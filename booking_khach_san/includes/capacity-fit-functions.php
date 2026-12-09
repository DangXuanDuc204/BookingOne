<?php
/**
 * BookingOne — Unified 4-State Room & Combo Capacity Fit Classifier (BC178 Frozen Contract)
 *
 * Canonical single source of truth across all 8 layers:
 *   1. PHP Search & Listing Display
 *   2. Flask AI Recommendation & Combo Solver (100% parity with BookingOne_AI/src/bo_giai_to_hop_phong.py)
 *   3. Operator Combo Finder
 *   4. Hotel & Room Detail Pages
 *   5. Checkout & Booking Request Forms
 *   6. Server-Side Booking & Inventory Validation
 *   7. Hotel Admin Room Management
 *   8. Admin Tong Governance & Data Classification
 *
 * Strict Honesty Rules:
 *   - NEVER fabricates adult=1/2 or child=2 when DB columns are NULL.
 *   - NEVER renders '0 người lớn' or '0 NL' for NULL capacity fields.
 *   - Enforces Tong_Suc_Chua_Toi_Da alongside So_Nguoi_Lon_Toi_Da and So_Tre_Em_Toi_Da.
 *   - allow_instant_booking is TRUE strictly when state === BO_CAP_VERIFIED_FIT.
 */

if (!defined('BO_CAP_VERIFIED_FIT')) {
    define('BO_CAP_VERIFIED_FIT', 'VERIFIED_FIT');
}
if (!defined('BO_CAP_CONDITIONAL_FIT')) {
    define('BO_CAP_CONDITIONAL_FIT', 'CONDITIONAL_FIT');
}
if (!defined('BO_CAP_UNKNOWN_CAPACITY')) {
    define('BO_CAP_UNKNOWN_CAPACITY', 'UNKNOWN_CAPACITY');
}
if (!defined('BO_CAP_NOT_FIT')) {
    define('BO_CAP_NOT_FIT', 'NOT_FIT');
}

if (!function_exists('boCapParsePositiveInt')) {
    /**
     * Parse positive integer (> 0) from mixed DB/array input; returns null when absent, empty, or <= 0.
     *
     * @param mixed $value
     * @return int|null
     */
    function boCapParsePositiveInt($value): ?int
    {
        if ($value === null || $value === '' || is_bool($value)) {
            return null;
        }
        if (!is_numeric($value)) {
            return null;
        }
        $n = (int)$value;
        return $n > 0 ? $n : null;
    }
}

if (!function_exists('boCapParseNonNegativeInt')) {
    /**
     * Parse non-negative integer (>= 0) from mixed DB/array input; returns null when absent, empty, or < 0.
     * Preserves explicit 0 (distinct from NULL).
     *
     * @param mixed $value
     * @return int|null
     */
    function boCapParseNonNegativeInt($value): ?int
    {
        if ($value === null || $value === '' || is_bool($value)) {
            return null;
        }
        if (!is_numeric($value)) {
            return null;
        }
        $n = (int)$value;
        return $n >= 0 ? $n : null;
    }
}

if (!function_exists('boCapPickFirstKey')) {
    /**
     * Return first existing key's value from an associative array, or null.
     *
     * @param array $row
     * @param array $keys
     * @return mixed
     */
    function boCapPickFirstKey(array $row, array $keys)
    {
        foreach ($keys as $k) {
            if (array_key_exists($k, $row)) {
                return $row[$k];
            }
        }
        return null;
    }
}

if (!function_exists('boExtractRoomCapacityMeta')) {
    /**
     * Normalize raw room row capacity columns without fabricating any NULL defaults.
     *
     * @param array $roomRow
     * @return array
     */
    function boExtractRoomCapacityMeta(array $roomRow): array
    {
        $rawAdults = boCapPickFirstKey($roomRow, [
            'So_Nguoi_Lon_Toi_Da',
            'so_nguoi_lon_toi_da',
            'max_adults',
        ]);
        $rawChildren = boCapPickFirstKey($roomRow, [
            'So_Tre_Em_Toi_Da',
            'so_tre_em_toi_da',
            'max_children',
        ]);
        $rawTotal = boCapPickFirstKey($roomRow, [
            'Tong_Suc_Chua_Toi_Da',
            'tong_suc_chua_toi_da',
            'max_total',
        ]);

        $maxAdults = boCapParsePositiveInt($rawAdults);
        $maxChildren = boCapParseNonNegativeInt($rawChildren);
        $maxTotal = boCapParsePositiveInt($rawTotal);

        if ($maxAdults !== null) {
            $effectiveChildren = $maxChildren !== null ? $maxChildren : 0;
            $effectiveTotal = $maxTotal !== null ? $maxTotal : ($maxAdults + $effectiveChildren);
            $intrinsicTier = 'explicit_adult';
        } elseif ($maxTotal !== null) {
            $effectiveChildren = $maxChildren !== null ? $maxChildren : 0;
            $effectiveTotal = $maxTotal;
            $intrinsicTier = 'total_only';
        } else {
            $effectiveChildren = $maxChildren !== null ? $maxChildren : 0;
            $effectiveTotal = null;
            $intrinsicTier = 'unknown';
        }

        return [
            'max_adults' => $maxAdults,
            'max_children' => $maxChildren,
            'effective_children' => $effectiveChildren,
            'max_total' => $maxTotal,
            'effective_total' => $effectiveTotal,
            'intrinsic_tier' => $intrinsicTier,
        ];
    }
}

if (!function_exists('boCapStateMeta')) {
    /**
     * Canonical rank, badge label, tone, and booking policy flags per 4-state enum.
     *
     * @param string $state
     * @return array
     */
    function boCapStateMeta(string $state): array
    {
        switch ($state) {
            case BO_CAP_VERIFIED_FIT:
                return [
                    'rank_priority' => 1,
                    'allow_instant_booking' => true,
                    'requires_adult_limit_confirmation' => false,
                    'badge_vi' => 'Đáp ứng xác thực sức chứa',
                    'badge_tone' => 'emerald',
                ];
            case BO_CAP_CONDITIONAL_FIT:
                return [
                    'rank_priority' => 2,
                    'allow_instant_booking' => false,
                    'requires_adult_limit_confirmation' => true,
                    'badge_vi' => 'Phù hợp có điều kiện — cần xác nhận giới hạn người lớn',
                    'badge_tone' => 'amber',
                ];
            case BO_CAP_UNKNOWN_CAPACITY:
                return [
                    'rank_priority' => 3,
                    'allow_instant_booking' => false,
                    'requires_adult_limit_confirmation' => true,
                    'badge_vi' => 'Chưa công bố sức chứa',
                    'badge_tone' => 'slate',
                ];
            case BO_CAP_NOT_FIT:
            default:
                return [
                    'rank_priority' => 4,
                    'allow_instant_booking' => false,
                    'requires_adult_limit_confirmation' => false,
                    'badge_vi' => 'Không đủ sức chứa',
                    'badge_tone' => 'rose',
                ];
        }
    }
}

if (!function_exists('boClassifyRoomCapacityFit')) {
    /**
     * Classify a single room type (with quantity $rooms >= 1) into the unified 4-state capacity model.
     *
     * @param array $roomRow  Row containing So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da, Tong_Suc_Chua_Toi_Da
     * @param int   $adults   Requested adults (normalized to >= 1)
     * @param int   $children Requested children (normalized to >= 0)
     * @param int   $rooms    Number of identical rooms of this type (normalized to >= 1)
     * @return array
     */
    function boClassifyRoomCapacityFit(array $roomRow, int $adults, int $children = 0, int $rooms = 1): array
    {
        $reqAdults = max(1, (int)$adults);
        $reqChildren = max(0, (int)$children);
        $reqTotal = $reqAdults + $reqChildren;
        $reqRooms = max(1, (int)$rooms);

        $meta = boExtractRoomCapacityMeta($roomRow);
        $maxAdults = $meta['max_adults'];
        $maxChildren = $meta['max_children'];
        $effectiveChildren = $meta['effective_children'];
        $maxTotal = $meta['max_total'];
        $effectiveTotal = $meta['effective_total'];

        $minRoomsVerified = null;
        $minRoomsConditional = null;
        $extraBedRequired = false;
        $extraBedFeeVnd = null;
        $effectiveTotalWithExtraBed = null;

        if ($maxAdults !== null) {
            // Explicit adult capacity declared: VERIFIED_FIT, CONDITIONAL_FIT (extra bed +1), or NOT_FIT.
            // [BC179 AUD-BC179-06/07 Theorem 1] Every occupied room slot must have >= 1 adult (reqRooms <= reqAdults),
            // so per-room supervised child capacity is c_tilde = max(0, min(perRoomChildCap, perRoomTotalCap - 1))
            // and effective joint capacity is t_hat = min(perRoomAdultCap + c_tilde, perRoomTotalCap).
            $perRoomAdultCap = min($maxAdults, (int)$effectiveTotal);
            $perRoomChildCap = min($effectiveChildren, (int)$effectiveTotal);
            $perRoomTotalCap = (int)$effectiveTotal;
            $perRoomSupChild = max(0, min($perRoomChildCap, $perRoomTotalCap - 1));
            $perRoomSupTotal = min($perRoomAdultCap + $perRoomSupChild, $perRoomTotalCap);

            $totalAdultCap    = $perRoomAdultCap * $reqRooms;
            $totalSupChildCap = $perRoomSupChild * $reqRooms;
            $totalSupGuestCap = $perRoomSupTotal * $reqRooms;

            // Compute minimum rooms required for VERIFIED_FIT (when feasible under adult supervision K <= reqAdults)
            if ($perRoomAdultCap >= 1 && $perRoomTotalCap >= 1 && ($reqChildren === 0 || $perRoomSupChild > 0)) {
                $rA = (int)ceil($reqAdults / max(1, $perRoomAdultCap));
                $rC = $reqChildren > 0 ? (int)ceil($reqChildren / max(1, $perRoomSupChild)) : 1;
                $rT = (int)ceil($reqTotal / max(1, $perRoomSupTotal));
                $candMinK = max(1, $rA, $rC, $rT);
                if ($candMinK <= $reqAdults) {
                    $minRoomsVerified = $candMinK;
                }
            }

            if (
                $reqRooms <= $reqAdults
                && $perRoomAdultCap >= 1
                && $perRoomTotalCap >= 1
                && $totalAdultCap >= $reqAdults
                && $totalSupChildCap >= $reqChildren
                && $totalSupGuestCap >= $reqTotal
            ) {
                $state = BO_CAP_VERIFIED_FIT;
                $reasonCode = 'verified_fit';
            } else {
                // [BC182 Parity] Mirror Python conditional_extra_bed (+1 extra bed when Cho_Phep_Giuong_Phu == 1).
                // Hard constraints remain 100% intact: adults NEVER exceed max_adults, children NEVER exceed eff_c.
                $rawAllowExtraBed = boCapPickFirstKey($roomRow, [
                    'Cho_Phep_Giuong_Phu',
                    'cho_phep_giuong_phu',
                    'allow_extra_bed',
                ]);
                $allowExtraBed = ($rawAllowExtraBed === true)
                    || ($rawAllowExtraBed !== null && $rawAllowExtraBed !== '' && is_numeric($rawAllowExtraBed) && (int)$rawAllowExtraBed === 1);
                $extraBedMatched = false;

                if ($allowExtraBed) {
                    $effTotalEb = $perRoomTotalCap + 1;
                    $perRoomAdultCapEb = min($maxAdults, $effTotalEb);
                    $perRoomChildCapEb = min($effectiveChildren, $effTotalEb);
                    $perRoomSupChildEb = max(0, min($perRoomChildCapEb, $effTotalEb - 1));
                    $perRoomSupTotalEb = min($perRoomAdultCapEb + $perRoomSupChildEb, $effTotalEb);

                    if ($perRoomAdultCapEb >= 1 && $effTotalEb >= 1 && ($reqChildren === 0 || $perRoomSupChildEb > 0)) {
                        $rAEb = (int)ceil($reqAdults / max(1, $perRoomAdultCapEb));
                        $rCEb = $reqChildren > 0 ? (int)ceil($reqChildren / max(1, $perRoomSupChildEb)) : 1;
                        $rTEb = (int)ceil($reqTotal / max(1, $perRoomSupTotalEb));
                        $candCondKEb = max(1, $rAEb, $rCEb, $rTEb);
                        if ($candCondKEb <= $reqAdults) {
                            $minRoomsConditional = $candCondKEb;
                        }
                    }

                    if (
                        $reqRooms <= $reqAdults
                        && $perRoomAdultCapEb >= 1
                        && $effTotalEb >= 1
                        && ($perRoomAdultCapEb * $reqRooms) >= $reqAdults
                        && ($perRoomSupChildEb * $reqRooms) >= $reqChildren
                        && ($perRoomSupTotalEb * $reqRooms) >= $reqTotal
                    ) {
                        $extraBedMatched = true;
                        $state = BO_CAP_CONDITIONAL_FIT;
                        $reasonCode = 'conditional_extra_bed';
                        $extraBedRequired = true;
                        $rawExtraFee = boCapPickFirstKey($roomRow, [
                            'Phi_Giuong_Phu',
                            'phi_giuong_phu',
                            'extra_bed_fee_vnd',
                        ]);
                        $extraBedFeeVnd = ($rawExtraFee !== null && $rawExtraFee !== '' && is_numeric($rawExtraFee))
                            ? (float)$rawExtraFee
                            : null;
                        $effectiveTotalWithExtraBed = $effTotalEb;
                    }
                }

                if (!$extraBedMatched) {
                    $state = BO_CAP_NOT_FIT;
                    if ($reqRooms > $reqAdults) {
                        $reasonCode = 'excess_rooms_exceed_adults';
                    } elseif ($totalAdultCap < $reqAdults) {
                        $reasonCode = 'adult_limit_exceeded';
                    } elseif (($perRoomChildCap * $reqRooms) < $reqChildren) {
                        $reasonCode = 'child_limit_exceeded';
                    } elseif ($totalSupChildCap < $reqChildren) {
                        $reasonCode = 'unsupervised_child_room';
                    } else {
                        $reasonCode = 'total_limit_exceeded';
                    }
                }
            }
        } elseif ($maxTotal !== null) {
            // Adult limit NULL, total capacity declared: either CONDITIONAL_FIT or NOT_FIT.
            $perRoomTotalCap = (int)$maxTotal;
            $perRoomChildCap = ($maxChildren !== null) ? min((int)$maxChildren, $perRoomTotalCap) : $perRoomTotalCap;
            $perRoomSupChild = max(0, min($perRoomChildCap, $perRoomTotalCap - 1));
            $totalGuestCap   = $perRoomTotalCap * $reqRooms;
            $childRawOk      = ($maxChildren === null) || (($perRoomChildCap * $reqRooms) >= $reqChildren);
            $childSupOk      = ($perRoomSupChild * $reqRooms) >= $reqChildren;

            // Compute minimum rooms required for CONDITIONAL_FIT (when feasible under K <= reqAdults)
            if ($perRoomTotalCap >= 1 && ($reqChildren === 0 || $perRoomSupChild > 0)) {
                $rT = (int)ceil($reqTotal / max(1, $perRoomTotalCap));
                $rC = $reqChildren > 0 ? (int)ceil($reqChildren / max(1, $perRoomSupChild)) : 1;
                $candCondK = max(1, $rT, $rC);
                if ($candCondK <= $reqAdults) {
                    $minRoomsConditional = $candCondK;
                }
            }

            if ($reqRooms <= $reqAdults && $perRoomTotalCap >= 1 && $totalGuestCap >= $reqTotal && $childRawOk && $childSupOk) {
                $state = BO_CAP_CONDITIONAL_FIT;
                $reasonCode = 'conditional_total_only';
            } else {
                $state = BO_CAP_NOT_FIT;
                if ($reqRooms > $reqAdults) {
                    $reasonCode = 'excess_rooms_exceed_adults';
                } elseif (!$childRawOk) {
                    $reasonCode = 'child_limit_exceeded';
                } elseif (!$childSupOk) {
                    $reasonCode = 'unsupervised_child_room';
                } else {
                    $reasonCode = 'total_limit_exceeded';
                }
            }
        } else {
            // Both max_adults and max_total are NULL: UNKNOWN_CAPACITY unless reqRooms > reqAdults or explicit child cap exceeded.
            if ($reqRooms > $reqAdults) {
                $state = BO_CAP_NOT_FIT;
                $reasonCode = 'excess_rooms_exceed_adults';
            } elseif ($maxChildren !== null && ((int)$maxChildren * $reqRooms) < $reqChildren) {
                $state = BO_CAP_NOT_FIT;
                $reasonCode = 'child_limit_exceeded';
            } else {
                $state = BO_CAP_UNKNOWN_CAPACITY;
                $reasonCode = 'unknown_both_null';
            }
        }

        $sm = boCapStateMeta($state);
        $badgeVi = ($reasonCode === 'conditional_extra_bed')
            ? 'Phù hợp có điều kiện — cần kê thêm giường phụ'
            : $sm['badge_vi'];

        return [
            'state' => $state,
            'rank_priority' => $sm['rank_priority'],
            'is_verified_fit' => ($state === BO_CAP_VERIFIED_FIT),
            'is_conditional_fit' => ($state === BO_CAP_CONDITIONAL_FIT),
            'is_unknown_capacity' => ($state === BO_CAP_UNKNOWN_CAPACITY),
            'is_not_fit' => ($state === BO_CAP_NOT_FIT),
            'allow_instant_booking' => $sm['allow_instant_booking'],
            'requires_adult_limit_confirmation' => ($reasonCode === 'conditional_extra_bed') ? false : $sm['requires_adult_limit_confirmation'],
            'extra_bed_required' => $extraBedRequired,
            'extra_bed_fee_vnd' => $extraBedFeeVnd,
            'effective_total_with_extra_bed' => $effectiveTotalWithExtraBed,
            'max_adults' => $maxAdults,
            'max_children' => $maxChildren,
            'effective_children' => $effectiveChildren,
            'max_total' => $maxTotal,
            'effective_total' => $effectiveTotal,
            'min_rooms_verified' => $minRoomsVerified,
            'min_rooms_conditional' => $minRoomsConditional,
            'reason_code' => $reasonCode,
            'badge_vi' => $badgeVi,
            'badge_tone' => $sm['badge_tone'],
            'requested_adults' => $reqAdults,
            'requested_children' => $reqChildren,
            'requested_rooms' => $reqRooms,
        ];
    }
}

if (!function_exists('boClassifyComboCapacityFit')) {
    /**
     * Classify a multi-room (homogeneous or mixed room types) allocation into the unified 4-state model.
     *
     * Uses exact concave piecewise-linear integer guest assignment across heterogeneous room slots:
     *   For each slot i with (A_i, C_i, T_i) where A_i <= T_i and C_i <= T_i:
     *   - Free adult slots without reducing child capacity: F_i = min(A_i, T_i - C_i)
     *   - Shared adult slots (each adult reduces child capacity by 1): S_i = A_i - F_i
     *   Exact assignment exists iff sum(A_i) >= adults, sum(C_i) >= children, sum(T_i) >= adults + children,
     *   AND sum(C_i) - max(0, adults - sum(F_i)) >= children.
     *
     * @param array $roomItems List of ['room' => $roomRow, 'qty' => int] (also accepts flat room rows with 'qty'/'So_Luong')
     * @param int   $adults    Requested adults (normalized to >= 1)
     * @param int   $children  Requested children (normalized to >= 0)
     * @return array
     */
    function boClassifyComboCapacityFit(array $roomItems, int $adults, int $children = 0): array
    {
        $reqAdults = max(1, (int)$adults);
        $reqChildren = max(0, (int)$children);
        $reqTotal = $reqAdults + $reqChildren;

        $perRoomStates = [];
        $slots = [];
        $hasUnknown = false;
        $hasConditional = false;

        $allHaveAdults = true;
        $allHaveChildren = true;
        $allHaveTotal = true;
        $sumRawAdults = 0;
        $sumRawChildren = 0;
        $sumEffectiveChildren = 0;
        $sumRawTotal = 0;
        $sumEffectiveTotal = 0;
        $totalRooms = 0;

        foreach ($roomItems as $idx => $item) {
            if (!is_array($item)) {
                continue;
            }
            if (isset($item['room']) && is_array($item['room'])) {
                $roomRow = $item['room'];
                $qty = (int)($item['qty'] ?? $item['So_Luong'] ?? 1);
            } else {
                $roomRow = $item;
                $qty = (int)($item['qty'] ?? $item['So_Luong'] ?? 1);
            }
            if ($qty <= 0) {
                continue;
            }

            $meta = boExtractRoomCapacityMeta($roomRow);
            $roomId = boCapPickFirstKey($roomRow, ['Ma_Loai_Phong', 'ma_loai_phong', 'id', 'room_id']);
            $roomName = (string)(boCapPickFirstKey($roomRow, ['Ten_Loai_Phong', 'ten_loai_phong', 'name', 'room_name']) ?? '');
            $singleFit = boClassifyRoomCapacityFit($roomRow, $reqAdults, $reqChildren, $qty);

            $perRoomStates[] = [
                'room_id' => $roomId !== null ? (int)$roomId : null,
                'room_name' => $roomName,
                'qty' => $qty,
                'intrinsic_tier' => $meta['intrinsic_tier'],
                'single_room_type_state' => $singleFit['state'],
                'max_adults' => $meta['max_adults'],
                'max_children' => $meta['max_children'],
                'effective_children' => $meta['effective_children'],
                'max_total' => $meta['max_total'],
                'effective_total' => $meta['effective_total'],
            ];

            $totalRooms += $qty;

            if ($meta['intrinsic_tier'] === 'unknown') {
                $hasUnknown = true;
                $allHaveAdults = false;
                $allHaveTotal = false;
            } elseif ($meta['intrinsic_tier'] === 'total_only') {
                $hasConditional = true;
                $allHaveAdults = false;
                $sumRawTotal += (int)$meta['max_total'] * $qty;
                $sumEffectiveTotal += (int)$meta['effective_total'] * $qty;
            } else {
                $sumRawAdults += (int)$meta['max_adults'] * $qty;
                if ($meta['max_total'] !== null) {
                    $sumRawTotal += (int)$meta['max_total'] * $qty;
                } else {
                    $allHaveTotal = false;
                }
                $sumEffectiveTotal += (int)$meta['effective_total'] * $qty;
            }

            if ($meta['max_children'] !== null) {
                $sumRawChildren += (int)$meta['max_children'] * $qty;
            } else {
                $allHaveChildren = false;
            }
            $sumEffectiveChildren += (int)$meta['effective_children'] * $qty;

            // Expand individual room slots for exact assignment
            for ($q = 0; $q < $qty; $q++) {
                if ($meta['intrinsic_tier'] === 'explicit_adult') {
                    $t = (int)$meta['effective_total'];
                    $a = min((int)$meta['max_adults'], $t);
                    $c = min((int)$meta['effective_children'], $t);
                } elseif ($meta['intrinsic_tier'] === 'total_only') {
                    $t = (int)$meta['max_total'];
                    $a = $t;
                    $c = $meta['max_children'] !== null ? min((int)$meta['max_children'], $t) : $t;
                } else {
                    $t = null;
                    $a = null;
                    $c = $meta['max_children'];
                }

                $slots[] = [
                    'item_index' => $idx,
                    'slot_no' => count($slots) + 1,
                    'room_id' => $roomId !== null ? (int)$roomId : null,
                    'room_name' => $roomName,
                    'tier' => $meta['intrinsic_tier'],
                    'cap_a' => $a,
                    'cap_c' => $c,
                    'cap_t' => $t,
                ];
            }
        }

        if ($totalRooms === 0) {
            $sm = boCapStateMeta(BO_CAP_NOT_FIT);
            return [
                'state' => BO_CAP_NOT_FIT,
                'rank_priority' => $sm['rank_priority'],
                'is_verified_fit' => false,
                'is_conditional_fit' => false,
                'is_unknown_capacity' => false,
                'is_not_fit' => true,
                'allow_instant_booking' => false,
                'requires_adult_limit_confirmation' => false,
                'max_adults' => null,
                'max_children' => null,
                'effective_children' => 0,
                'max_total' => null,
                'effective_total' => null,
                'min_rooms_verified' => null,
                'min_rooms_conditional' => null,
                'reason_code' => 'empty_combo',
                'badge_vi' => $sm['badge_vi'],
                'badge_tone' => $sm['badge_tone'],
                'requested_adults' => $reqAdults,
                'requested_children' => $reqChildren,
                'requested_rooms' => 0,
                'per_room_states' => [],
                'allocation_plan' => [],
            ];
        }

        $aggMaxAdults = $allHaveAdults ? $sumRawAdults : null;
        $aggMaxChildren = $allHaveChildren ? $sumRawChildren : null;
        $aggMaxTotal = ($allHaveTotal && !$hasUnknown) ? $sumRawTotal : null;
        $aggEffectiveTotal = !$hasUnknown ? $sumEffectiveTotal : null;

        // [BC179 AUD-BC179-06/07 Invariant I3] Mandatory per-room adult supervision: every occupied room requires >= 1 adult.
        if ($totalRooms > $reqAdults) {
            $sm = boCapStateMeta(BO_CAP_NOT_FIT);
            return [
                'state' => BO_CAP_NOT_FIT,
                'rank_priority' => $sm['rank_priority'],
                'is_verified_fit' => false,
                'is_conditional_fit' => false,
                'is_unknown_capacity' => false,
                'is_not_fit' => true,
                'allow_instant_booking' => false,
                'requires_adult_limit_confirmation' => false,
                'max_adults' => $aggMaxAdults,
                'max_children' => $aggMaxChildren,
                'effective_children' => $sumEffectiveChildren,
                'max_total' => $aggMaxTotal,
                'effective_total' => $aggEffectiveTotal,
                'min_rooms_verified' => null,
                'min_rooms_conditional' => null,
                'reason_code' => 'excess_rooms_exceed_adults',
                'badge_vi' => $sm['badge_vi'],
                'badge_tone' => $sm['badge_tone'],
                'requested_adults' => $reqAdults,
                'requested_children' => $reqChildren,
                'requested_rooms' => $totalRooms,
                'per_room_states' => $perRoomStates,
                'allocation_plan' => [],
            ];
        }

        // Rule 1: Any UNKNOWN_CAPACITY member room prevents VERIFIED_FIT and CONDITIONAL_FIT.
        if ($hasUnknown) {
            // Only mark NOT_FIT if explicit child bounds across ALL rooms make children provably impossible.
            if ($allHaveChildren && $sumRawChildren < $reqChildren) {
                $state = BO_CAP_NOT_FIT;
                $reasonCode = 'child_limit_exceeded';
            } else {
                $state = BO_CAP_UNKNOWN_CAPACITY;
                $reasonCode = 'unknown_member_room';
            }
            $sm = boCapStateMeta($state);
            return [
                'state' => $state,
                'rank_priority' => $sm['rank_priority'],
                'is_verified_fit' => false,
                'is_conditional_fit' => false,
                'is_unknown_capacity' => ($state === BO_CAP_UNKNOWN_CAPACITY),
                'is_not_fit' => ($state === BO_CAP_NOT_FIT),
                'allow_instant_booking' => false,
                'requires_adult_limit_confirmation' => $sm['requires_adult_limit_confirmation'],
                'max_adults' => null,
                'max_children' => $aggMaxChildren,
                'effective_children' => $sumEffectiveChildren,
                'max_total' => null,
                'effective_total' => null,
                'min_rooms_verified' => null,
                'min_rooms_conditional' => null,
                'reason_code' => $reasonCode,
                'badge_vi' => $sm['badge_vi'],
                'badge_tone' => $sm['badge_tone'],
                'requested_adults' => $reqAdults,
                'requested_children' => $reqChildren,
                'requested_rooms' => $totalRooms,
                'per_room_states' => $perRoomStates,
                'allocation_plan' => [],
            ];
        }

        // [BC179 AUD-BC179-06/07 Theorem 1] Exact O(1) slot-order-invariant supervised integer guest assignment:
        // For each slot s in 1..K (with 1 <= K <= reqAdults):
        //   c_tilde_s = max(0, min(c_s, t_s - 1))   [supervised child cap after reserving >= 1 adult in slot s]
        //   t_hat_s   = min(a_s + c_tilde_s, t_s)   [effective joint cap under supervision]
        // Supervised allocation (forall s: adult_s >= 1, sum(adult_s)=A, sum(child_s)=C) exists IFF:
        //   (1) sum(a_s) >= A, (2) sum(c_tilde_s) >= C, and (3) sum(t_hat_s) >= A + C.
        $sumCapA  = 0;
        $sumCapC  = 0;
        $sumCapT  = 0;
        $sumSupC  = 0;
        $sumSupT  = 0;
        $anyZeroAdultSlot = false;

        foreach ($slots as $sIdx => &$slot) {
            $aCap = (int)$slot['cap_a'];
            $cCap = (int)$slot['cap_c'];
            $tCap = (int)$slot['cap_t'];
            if ($aCap < 1 || $tCap < 1) {
                $anyZeroAdultSlot = true;
            }
            $cTilde = max(0, min($cCap, $tCap - 1));
            $tHat   = min($aCap + $cTilde, $tCap);

            $remACap      = max(0, $aCap - 1);
            $remTCap      = max(0, $tHat - 1);
            $freeExtraA   = max(0, min($remACap, $remTCap - $cTilde));
            $sharedExtraA = max(0, $remACap - $freeExtraA);

            $slot['orig_idx']       = $sIdx;
            $slot['c_tilde']        = $cTilde;
            $slot['t_hat']          = $tHat;
            $slot['free_extra_a']   = $freeExtraA;
            $slot['shared_extra_a'] = $sharedExtraA;
            $slot['alloc_a']        = 0;
            $slot['alloc_c']        = 0;

            $sumCapA += $aCap;
            $sumCapC += $cCap;
            $sumCapT += $tCap;
            $sumSupC += $cTilde;
            $sumSupT += $tHat;
        }
        unset($slot);

        $feasible = (
            !$anyZeroAdultSlot
            && $totalRooms <= $reqAdults
            && $sumCapA >= $reqAdults
            && $sumSupC >= $reqChildren
            && $sumSupT >= $reqTotal
        );

        $allocationPlan = [];
        if ($feasible) {
            // Canonical slot order (room_id ASC, cap_a ASC, cap_t ASC, orig_idx ASC) guarantees 100% commutativity
            $sortedOrder = array_keys($slots);
            usort($sortedOrder, static function (int $ia, int $ib) use ($slots): int {
                $ra = (int)($slots[$ia]['room_id'] ?? 0);
                $rb = (int)($slots[$ib]['room_id'] ?? 0);
                if ($ra !== $rb) return $ra <=> $rb;
                $aa = (int)$slots[$ia]['cap_a'];
                $ab = (int)$slots[$ib]['cap_a'];
                if ($aa !== $ab) return $aa <=> $ab;
                $ta = (int)$slots[$ia]['cap_t'];
                $tb = (int)$slots[$ib]['cap_t'];
                if ($ta !== $tb) return $ta <=> $tb;
                return $ia <=> $ib;
            });

            // Pass 0: Reserve 1 mandatory supervising adult in EVERY physical room slot
            foreach ($sortedOrder as $si) {
                $slots[$si]['alloc_a'] = 1;
            }
            $remAdults = $reqAdults - $totalRooms;

            // Pass 1: Place extra adults into zero-child-tradeoff capacity (free_extra_a)
            foreach ($sortedOrder as $si) {
                if ($remAdults <= 0) {
                    break;
                }
                $take = min((int)$slots[$si]['free_extra_a'], $remAdults);
                if ($take > 0) {
                    $slots[$si]['alloc_a'] += $take;
                    $remAdults -= $take;
                }
            }

            // Pass 2: Place remaining extra adults into shared capacity (shared_extra_a)
            foreach ($sortedOrder as $si) {
                if ($remAdults <= 0) {
                    break;
                }
                $take = min((int)$slots[$si]['shared_extra_a'], $remAdults);
                if ($take > 0) {
                    $slots[$si]['alloc_a'] += $take;
                    $remAdults -= $take;
                }
            }

            // Pass 3: Place children up to min(cap_c, cap_t - alloc_a) (every slot already has alloc_a >= 1!)
            $remChildren = $reqChildren;
            foreach ($sortedOrder as $si) {
                if ($remChildren <= 0) {
                    break;
                }
                $remCapC = max(0, min((int)$slots[$si]['cap_c'], (int)$slots[$si]['cap_t'] - (int)$slots[$si]['alloc_a']));
                $take = min($remCapC, $remChildren);
                if ($take > 0) {
                    $slots[$si]['alloc_c'] += $take;
                    $remChildren -= $take;
                }
            }

            // Defensive mathematical conservation verification (remAdults === 0 && remChildren === 0)
            if ($remAdults !== 0 || $remChildren !== 0) {
                $feasible = false;
            } else {
                foreach ($slots as $slot) {
                    $allocationPlan[] = [
                        'slot_no' => $slot['slot_no'],
                        'room_id' => $slot['room_id'],
                        'room_name' => $slot['room_name'],
                        'tier' => $slot['tier'],
                        'adults' => $slot['alloc_a'],
                        'children' => $slot['alloc_c'],
                        'total' => $slot['alloc_a'] + $slot['alloc_c'],
                    ];
                }
            }
        }

        if ($feasible) {
            if ($hasConditional) {
                $state = BO_CAP_CONDITIONAL_FIT;
                $reasonCode = 'conditional_combo_total_only';
            } else {
                $state = BO_CAP_VERIFIED_FIT;
                $reasonCode = 'verified_combo_fit';
            }
        } else {
            $state = BO_CAP_NOT_FIT;
            if ($anyZeroAdultSlot || $sumCapA < $reqAdults) {
                $reasonCode = 'adult_limit_exceeded';
            } elseif ($sumCapC < $reqChildren) {
                $reasonCode = 'child_limit_exceeded';
            } elseif ($sumSupC < $reqChildren) {
                $reasonCode = 'unsupervised_child_room';
            } else {
                $reasonCode = 'total_limit_exceeded';
            }
        }

        $sm = boCapStateMeta($state);

        return [
            'state' => $state,
            'rank_priority' => $sm['rank_priority'],
            'is_verified_fit' => ($state === BO_CAP_VERIFIED_FIT),
            'is_conditional_fit' => ($state === BO_CAP_CONDITIONAL_FIT),
            'is_unknown_capacity' => ($state === BO_CAP_UNKNOWN_CAPACITY),
            'is_not_fit' => ($state === BO_CAP_NOT_FIT),
            'allow_instant_booking' => $sm['allow_instant_booking'],
            'requires_adult_limit_confirmation' => $sm['requires_adult_limit_confirmation'],
            'max_adults' => $aggMaxAdults,
            'max_children' => $aggMaxChildren,
            'effective_children' => $sumEffectiveChildren,
            'max_total' => $aggMaxTotal,
            'effective_total' => $aggEffectiveTotal,
            'min_rooms_verified' => null,
            'min_rooms_conditional' => null,
            'reason_code' => $reasonCode,
            'badge_vi' => $sm['badge_vi'],
            'badge_tone' => $sm['badge_tone'],
            'requested_adults' => $reqAdults,
            'requested_children' => $reqChildren,
            'requested_rooms' => $totalRooms,
            'per_room_states' => $perRoomStates,
            'allocation_plan' => $allocationPlan,
        ];
    }
}

if (!function_exists('boFormatRoomCapacityBadgeVi')) {
    /**
     * Format honest Vietnamese badge label, detail text, and semantic color tone from a fit result.
     *
     * Guarantees:
     *   - NEVER renders '0 người lớn' or '0 NL' for NULL capacity.
     *   - UNKNOWN_CAPACITY -> 'Chưa công bố sức chứa'
     *   - CONDITIONAL_FIT  -> 'Tối đa N khách (chưa tách giới hạn người lớn)'
     *
     * @param array $fitResult Output of boClassifyRoomCapacityFit() or boClassifyComboCapacityFit()
     * @param bool  $showNumbers Include numeric capacity details when truthfully available
     * @return array{label_vi: string, detail_vi: string, tone: string}
     */
    function boFormatRoomCapacityBadgeVi(array $fitResult, bool $showNumbers = true): array
    {
        $state = (string)($fitResult['state'] ?? BO_CAP_UNKNOWN_CAPACITY);
        $sm = boCapStateMeta($state);
        $labelVi = (string)($fitResult['badge_vi'] ?? $sm['badge_vi']);
        $tone = (string)($fitResult['badge_tone'] ?? $sm['badge_tone']);

        $maxAdults = isset($fitResult['max_adults']) ? boCapParsePositiveInt($fitResult['max_adults']) : null;
        $maxChildren = array_key_exists('max_children', $fitResult)
            ? boCapParseNonNegativeInt($fitResult['max_children'])
            : null;
        $maxTotal = isset($fitResult['max_total']) ? boCapParsePositiveInt($fitResult['max_total']) : null;
        $effectiveTotal = isset($fitResult['effective_total'])
            ? boCapParsePositiveInt($fitResult['effective_total'])
            : ($maxTotal !== null ? $maxTotal : null);

        if ($state === BO_CAP_UNKNOWN_CAPACITY) {
            return [
                'label_vi' => 'Chưa công bố sức chứa',
                'detail_vi' => 'Chưa công bố sức chứa',
                'tone' => 'slate',
            ];
        }

        if ($state === BO_CAP_CONDITIONAL_FIT) {
            if (($fitResult['reason_code'] ?? '') === 'conditional_extra_bed') {
                $ebTotal = isset($fitResult['effective_total_with_extra_bed'])
                    ? boCapParsePositiveInt($fitResult['effective_total_with_extra_bed'])
                    : ($effectiveTotal !== null ? $effectiveTotal + 1 : null);
                if ($showNumbers && $maxAdults !== null && $effectiveTotal !== null) {
                    $detailVi = 'Tối đa ' . $maxAdults . ' người lớn'
                        . (($maxChildren !== null && $maxChildren > 0) ? (', ' . $maxChildren . ' trẻ em') : '')
                        . ' (tổng chuẩn ' . $effectiveTotal . ' khách; +1 giường phụ = ' . ($ebTotal ?? ($effectiveTotal + 1)) . ' khách)';
                } else {
                    $detailVi = 'Cần kê thêm giường phụ và xác nhận với khách sạn';
                }
                return [
                    'label_vi' => 'Phù hợp có điều kiện — cần kê thêm giường phụ',
                    'detail_vi' => $detailVi,
                    'tone' => 'amber',
                ];
            }
            if ($showNumbers && $maxTotal !== null) {
                if ($maxChildren !== null && $maxChildren > 0) {
                    $detailVi = 'Tối đa ' . $maxTotal . ' khách (tối đa ' . $maxChildren . ' trẻ em; chưa tách giới hạn người lớn)';
                } else {
                    $detailVi = 'Tối đa ' . $maxTotal . ' khách (chưa tách giới hạn người lớn)';
                }
            } else {
                $detailVi = 'Cần xác nhận giới hạn người lớn với khách sạn';
            }

            return [
                'label_vi' => $labelVi,
                'detail_vi' => $detailVi,
                'tone' => 'amber',
            ];
        }

        // Build truthful numeric capacity summary for VERIFIED_FIT or NOT_FIT
        $detailVi = '';
        if ($showNumbers) {
            if ($maxAdults !== null) {
                $detailVi = 'Tối đa ' . $maxAdults . ' người lớn';
                if ($maxChildren !== null && $maxChildren > 0) {
                    $detailVi .= ', ' . $maxChildren . ' trẻ em';
                    $sumAC = $maxAdults + $maxChildren;
                    if ($effectiveTotal !== null && $effectiveTotal !== $sumAC) {
                        $detailVi .= ' (tổng tối đa ' . $effectiveTotal . ' khách)';
                    }
                } elseif ($maxTotal !== null && $maxTotal !== $maxAdults) {
                    $detailVi .= ' (tổng tối đa ' . $maxTotal . ' khách)';
                }
            } elseif ($maxTotal !== null) {
                $detailVi = 'Tối đa ' . $maxTotal . ' khách (chưa tách giới hạn người lớn)';
            } else {
                $detailVi = 'Chưa công bố sức chứa';
            }
        } else {
            $detailVi = ($state === BO_CAP_VERIFIED_FIT)
                ? 'Sức chứa đã được xác thực'
                : 'Không đủ sức chứa cho số khách đã chọn';
        }

        return [
            'label_vi' => $labelVi,
            'detail_vi' => $detailVi,
            'tone' => $tone,
        ];
    }
}

if (!function_exists('boFormatRoomCapacitySummaryText')) {
    /**
     * Convenience helper for rendering static room capacity text (without a guest query),
     * guaranteed to never display '0 người lớn' or '0 NL' for NULL fields.
     *
     * @param array $roomRow
     * @return string
     */
    function boFormatRoomCapacitySummaryText(array $roomRow): string
    {
        $meta = boExtractRoomCapacityMeta($roomRow);
        if ($meta['max_adults'] !== null) {
            $text = 'Tối đa ' . $meta['max_adults'] . ' người lớn';
            if ($meta['max_children'] !== null && $meta['max_children'] > 0) {
                $text .= ', ' . $meta['max_children'] . ' trẻ em';
                $sumAC = $meta['max_adults'] + $meta['max_children'];
                if ($meta['effective_total'] !== null && $meta['effective_total'] !== $sumAC) {
                    $text .= ' (tổng tối đa ' . $meta['effective_total'] . ' khách)';
                }
            } elseif ($meta['max_total'] !== null && $meta['max_total'] !== $meta['max_adults']) {
                $text .= ' (tổng tối đa ' . $meta['max_total'] . ' khách)';
            }
            return $text;
        }
        if ($meta['max_total'] !== null) {
            return 'Tối đa ' . $meta['max_total'] . ' khách (chưa tách giới hạn người lớn)';
        }
        return 'Chưa công bố sức chứa';
    }
}
