#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
BookingOne BC181 — Human Evaluation Statistical Analysis Kit
===========================================================
Phân tích dữ liệu khảo sát người dùng thật (10-20 người tham gia, 6 kịch bản S1..S6,
5 tiêu chí thang đo Likert 1-5).

Nguyên tắc trung thực học thuật:
- TỪ CHỐI chạy phân tích nếu tệp CSV trống / chưa có dữ liệu thật (exit code 2).
- Chế độ `--render-template-preview` CHỈ vẽ khung biểu đồ trống có đóng dấu watermark
  "MẪU BIỂU ĐỒ TRỐNG — CHƯA CÓ DỮ LIỆU KHẢO SÁT THẬT", tuyệt đối không vẽ số liệu giả.
"""

from __future__ import annotations

import argparse
import csv
import json
import math
import sys
from pathlib import Path
from typing import Dict, List, Optional, Tuple

import matplotlib
matplotlib.use("Agg")
import matplotlib.pyplot as plt
import numpy as np

try:
    from scipy import stats as scipy_stats
except ImportError:
    scipy_stats = None


SCRIPT_DIR = Path(__file__).resolve().parent
DEFAULT_CSV = SCRIPT_DIR / "03_BANG_TONG_HOP_KET_QUA_MAU.csv"
DEFAULT_TEMPLATE_PNG = SCRIPT_DIR / "05_mau_bieu_do_human_eval_template.png"

REQUIRED_COLUMNS = [
    "participant_id",
    "scenario_id",
    "task_completed",
    "duration_sec",
    "relevance_1_5",
    "usefulness_1_5",
    "explainability_1_5",
    "ease_of_use_1_5",
    "satisfaction_1_5",
    "used_separate_ai_page",
    "notes",
]

CRITERIA = [
    ("relevance_1_5", "Phù hợp\n(Relevance)", "Mức độ phù hợp (Relevance)"),
    ("usefulness_1_5", "Hữu ích\n(Usefulness)", "Mức độ hữu ích (Usefulness)"),
    ("explainability_1_5", "Giải thích\n(Explainability)", "Khả năng giải thích (Explainability)"),
    ("ease_of_use_1_5", "Dễ sử dụng\n(Ease of Use)", "Mức độ dễ sử dụng (Ease of Use)"),
    ("satisfaction_1_5", "Hài lòng\n(Satisfaction)", "Mức độ hài lòng (Overall Satisfaction)"),
]

SCENARIOS = [
    ("S1", "S1: Tiết kiệm"),
    ("S2", "S2: Gia đình"),
    ("S3", "S3: Công tác"),
    ("S4", "S4: Nhóm đông"),
    ("S5", "S5: Tiện nghi"),
    ("S6", "S6: Dịch vụ"),
]


def configure_fonts() -> None:
    plt.rcParams["font.sans-serif"] = ["Segoe UI", "Arial", "DejaVu Sans"]
    plt.rcParams["axes.unicode_minus"] = False


def parse_float_or_none(val: str) -> Optional[float]:
    s = (val or "").strip()
    if s == "":
        return None
    try:
        return float(s.replace(",", "."))
    except ValueError:
        return None


def normalize_completion(val: str) -> Optional[str]:
    s = (val or "").strip().lower()
    if s == "":
        return None
    if s in {"completed", "hoan thanh", "hoàn thành", "1", "yes", "true", "pass"}:
        return "completed"
    if s in {"assisted", "hoan thanh co ho tro", "hoàn thành có hỗ trợ", "partial"}:
        return "assisted"
    if s in {"failed", "khong hoan thanh", "không hoàn thành", "0", "no", "false", "fail"}:
        return "failed"
    return "other"


def normalize_bool(val: str) -> Optional[int]:
    s = (val or "").strip().lower()
    if s == "":
        return None
    if s in {"1", "yes", "true", "co", "có"}:
        return 1
    if s in {"0", "no", "false", "khong", "không"}:
        return 0
    return None


def compute_descriptive_stats(values: List[float]) -> Dict[str, Optional[float]]:
    n = len(values)
    if n == 0:
        return {
            "n": 0,
            "mean": None,
            "sd": None,
            "median": None,
            "q1": None,
            "q3": None,
            "iqr": None,
            "ci95_low": None,
            "ci95_high": None,
        }
    arr = np.array(values, dtype=float)
    mean = float(np.mean(arr))
    sd = float(np.std(arr, ddof=1)) if n > 1 else 0.0
    median = float(np.median(arr))
    q1 = float(np.percentile(arr, 25))
    q3 = float(np.percentile(arr, 75))
    iqr = q3 - q1

    if n > 1 and sd > 0:
        se = sd / math.sqrt(n)
        if scipy_stats is not None:
            t_crit = float(scipy_stats.t.ppf(0.975, df=n - 1))
        else:
            t_crit = 1.96
        ci_low = max(1.0, mean - t_crit * se)
        ci_high = min(5.0, mean + t_crit * se)
    else:
        ci_low = mean
        ci_high = mean

    return {
        "n": n,
        "mean": round(mean, 4),
        "sd": round(sd, 4),
        "median": round(median, 4),
        "q1": round(q1, 4),
        "q3": round(q3, 4),
        "iqr": round(iqr, 4),
        "ci95_low": round(ci_low, 4),
        "ci95_high": round(ci_high, 4),
    }


def compute_cronbach_alpha(matrix: np.ndarray) -> Optional[float]:
    """
    Tính hệ số tin cậy nội tại Cronbach's Alpha.
    matrix: shape (N_observations, K_items), yêu cầu N >= 2 và K >= 2.
    """
    if matrix.ndim != 2 or matrix.shape[0] < 2 or matrix.shape[1] < 2:
        return None
    k = matrix.shape[1]
    item_vars = np.var(matrix, axis=0, ddof=1)
    total_scores = np.sum(matrix, axis=1)
    total_var = float(np.var(total_scores, ddof=1))
    if total_var <= 0:
        return None
    alpha = (k / (k - 1.0)) * (1.0 - float(np.sum(item_vars)) / total_var)
    return round(float(alpha), 4)


def render_template_preview(output_png: Path) -> None:
    """
    Vẽ biểu đồ khung mẫu TRỐNG (0 điểm giả lập) để minh họa cấu trúc trình bày
    trong báo cáo đồ án trước khi thu thập dữ liệu khảo sát thật.
    """
    configure_fonts()
    fig, (ax1, ax2) = plt.subplots(1, 2, figsize=(13.5, 5.6), dpi=160)
    fig.patch.set_facecolor("#ffffff")

    fig.suptitle(
        "Cấu trúc Biểu đồ Kết quả Đánh giá Người dùng (Human Evaluation — BookingOne BC181)\n"
        "[KHUNG MẪU TRỐNG — CHƯA CÓ DỮ LIỆU KHẢO SÁT THẬT]",
        fontsize=12.5,
        fontweight="bold",
        color="#1e293b",
        y=0.98,
    )

    # Panel 1: 5 Criteria placeholder (empty dashed outlines, NO fake values)
    crit_labels = [c[1] for c in CRITERIA]
    x1 = np.arange(len(crit_labels))
    ax1.set_title("Biểu đồ A: Điểm Trung bình & 95% CI theo 5 Tiêu chí (Likert 1–5)", fontsize=10.5, fontweight="bold", color="#0f4c81", pad=10)
    ax1.set_xticks(x1)
    ax1.set_xticklabels(crit_labels, fontsize=9)
    ax1.set_ylim(0, 5.4)
    ax1.set_yticks([1, 2, 3, 4, 5])
    ax1.set_ylabel("Điểm thang đo Likert (1 – 5)", fontsize=9.5)
    ax1.grid(axis="y", linestyle="--", alpha=0.45, color="#94a3b8")
    ax1.axhline(3.0, color="#64748b", linestyle=":", linewidth=1.0, label="Ngưỡng trung lập (3.0)")
    for xi in x1:
        ax1.bar(xi, 0.0, width=0.55, color="none", edgecolor="#cbd5e1", linestyle="--")
        ax1.text(xi, 2.5, "Chưa có\ndữ liệu", ha="center", va="center", fontsize=8.5, color="#94a3b8", style="italic")
    ax1.legend(loc="upper right", fontsize=8.5)
    ax1.spines["top"].set_visible(False)
    ax1.spines["right"].set_visible(False)

    # Panel 2: 6 Scenarios placeholder (empty grid, NO fake values)
    scen_labels = [s[1] for s in SCENARIOS]
    x2 = np.arange(len(scen_labels))
    ax2.set_title("Biểu đồ B: Điểm Trung bình Tổng hợp theo 6 Kịch bản (S1–S6)", fontsize=10.5, fontweight="bold", color="#0f4c81", pad=10)
    ax2.set_xticks(x2)
    ax2.set_xticklabels(scen_labels, fontsize=8.5, rotation=15, ha="right")
    ax2.set_xlim(-0.6, len(scen_labels) - 0.4)
    ax2.set_ylim(0, 5.4)
    ax2.set_yticks([1, 2, 3, 4, 5])
    ax2.set_ylabel("Điểm thang đo Likert (1 – 5)", fontsize=9.5)
    ax2.grid(axis="y", linestyle="--", alpha=0.45, color="#94a3b8")
    ax2.axhline(3.0, color="#64748b", linestyle=":", linewidth=1.0, label="Ngưỡng trung lập (3.0)")
    for xi in x2:
        ax2.text(xi, 2.5, "Trống", ha="center", va="center", fontsize=8.5, color="#94a3b8", style="italic")
    ax2.legend(loc="upper right", fontsize=8.5)
    ax2.spines["top"].set_visible(False)
    ax2.spines["right"].set_visible(False)

    # Prominent diagonal watermark across the entire figure
    fig.text(
        0.5,
        0.50,
        "MẪU BIỂU ĐỒ TRỐNG — CHƯA CÓ DỮ LIỆU KHẢO SÁT THẬT",
        fontsize=20,
        fontweight="bold",
        color="#dc2626",
        alpha=0.22,
        ha="center",
        va="center",
        rotation=18,
        bbox=dict(boxstyle="round,pad=0.6", facecolor="#fef2f2", edgecolor="#dc2626", alpha=0.28, linewidth=2),
    )

    fig.text(
        0.5,
        0.02,
        "Ghi chú: Hình này chỉ minh họa bố cục trực quan hóa (0 dữ liệu giả). Chạy 04_phan_tich_human_eval_bc181.py trên tệp CSV đã thu thập từ 10–20 người thật để sinh biểu đồ thật.",
        ha="center",
        fontsize=8.5,
        color="#475569",
    )

    plt.tight_layout(rect=[0.0, 0.05, 1.0, 0.90])
    output_png.parent.mkdir(parents=True, exist_ok=True)
    fig.savefig(output_png, dpi=160)
    plt.close(fig)
    print(f"[OK] Đã tạo ảnh mẫu biểu đồ trống (có watermark, 0 dữ liệu giả): {output_png}")


def load_and_validate_csv(csv_path: Path) -> List[Dict[str, str]]:
    if not csv_path.exists():
        raise FileNotFoundError(f"Không tìm thấy tệp dữ liệu: {csv_path}")

    with csv_path.open("r", encoding="utf-8-sig", newline="") as f:
        reader = csv.DictReader(f)
        if reader.fieldnames is None:
            raise ValueError("Tệp CSV không có dòng tiêu đề (header).")
        missing = [c for c in REQUIRED_COLUMNS if c not in reader.fieldnames]
        if missing:
            raise ValueError(f"Tệp CSV thiếu các cột bắt buộc: {', '.join(missing)}")
        rows = list(reader)

    return rows


def analyze_real_data(csv_path: Path, output_dir: Path) -> int:
    rows = load_and_validate_csv(csv_path)

    valid_rows = []
    score_cols = [c[0] for c in CRITERIA]
    for r in rows:
        scores = [parse_float_or_none(r.get(col, "")) for col in score_cols]
        comp = normalize_completion(r.get("task_completed", ""))
        dur = parse_float_or_none(r.get("duration_sec", ""))
        if any(s is not None for s in scores) or comp is not None or dur is not None:
            # Validate Likert bounds 1..5
            for col, s in zip(score_cols, scores):
                if s is not None and not (1.0 <= s <= 5.0):
                    raise ValueError(
                        f"Giá trị ngoài khoảng 1..5 tại participant={r.get('participant_id')}, "
                        f"scenario={r.get('scenario_id')}, cột {col}={s}"
                    )
            valid_rows.append(r)

    if len(valid_rows) == 0:
        print(
            "[TỪ CHỐI PHÂN TÍCH — DỮ LIỆU TRỐNG]\n"
            f"Tệp '{csv_path}' hiện là biểu mẫu trống (0 dòng khảo sát đã điền).\n"
            "Hệ thống tuyệt đối không tự sinh hay giả lập điểm khảo sát.\n"
            "- Để phân tích: hãy thu thập dữ liệu từ 10–20 người tham gia thật và điền vào CSV.\n"
            "- Để xem trước khung biểu đồ trống có đóng dấu watermark: chạy với cờ --render-template-preview.",
            file=sys.stderr,
        )
        return 2

    participants = sorted({(r.get("participant_id") or "").strip() for r in valid_rows if (r.get("participant_id") or "").strip()})

    # Overall per-criterion stats
    criteria_stats: Dict[str, Dict[str, Optional[float]]] = {}
    for col, _, full_label in CRITERIA:
        vals = [parse_float_or_none(r.get(col, "")) for r in valid_rows]
        vals_clean = [v for v in vals if v is not None]
        criteria_stats[col] = compute_descriptive_stats(vals_clean)
        criteria_stats[col]["label"] = full_label

    # Cronbach's Alpha across complete 5-item rows
    complete_matrix_rows = []
    for r in valid_rows:
        vals = [parse_float_or_none(r.get(col, "")) for col in score_cols]
        if all(v is not None for v in vals):
            complete_matrix_rows.append(vals)
    cronbach_alpha = compute_cronbach_alpha(np.array(complete_matrix_rows, dtype=float)) if len(complete_matrix_rows) >= 2 else None

    # Per-scenario stats
    scenario_stats: Dict[str, Dict] = {}
    for sid, sname in SCENARIOS:
        srows = [r for r in valid_rows if (r.get("scenario_id") or "").strip().upper() == sid]
        comps = [normalize_completion(r.get("task_completed", "")) for r in srows]
        comps_clean = [c for c in comps if c is not None]
        n_comp = sum(1 for c in comps_clean if c == "completed")
        n_asst = sum(1 for c in comps_clean if c == "assisted")
        n_fail = sum(1 for c in comps_clean if c == "failed")
        durs = [parse_float_or_none(r.get("duration_sec", "")) for r in srows]
        durs_clean = [d for d in durs if d is not None]
        ai_flags = [normalize_bool(r.get("used_separate_ai_page", "")) for r in srows]
        ai_clean = [a for a in ai_flags if a is not None]

        per_crit = {}
        all_s_scores = []
        for col, _, _ in CRITERIA:
            vals = [parse_float_or_none(r.get(col, "")) for r in srows]
            vals_clean = [v for v in vals if v is not None]
            per_crit[col] = compute_descriptive_stats(vals_clean)
            all_s_scores.extend(vals_clean)

        scenario_stats[sid] = {
            "name": sname,
            "n_rows": len(srows),
            "completion": {
                "completed": n_comp,
                "assisted": n_asst,
                "failed": n_fail,
                "total_answered": len(comps_clean),
                "unassisted_rate_pct": round(100.0 * n_comp / len(comps_clean), 2) if comps_clean else None,
                "overall_success_rate_pct": round(100.0 * (n_comp + n_asst) / len(comps_clean), 2) if comps_clean else None,
            },
            "duration_sec": {
                "n": len(durs_clean),
                "mean": round(float(np.mean(durs_clean)), 2) if durs_clean else None,
                "median": round(float(np.median(durs_clean)), 2) if durs_clean else None,
            },
            "used_separate_ai_page_pct": round(100.0 * sum(ai_clean) / len(ai_clean), 2) if ai_clean else None,
            "overall_score": compute_descriptive_stats(all_s_scores),
            "criteria": per_crit,
        }

    # Global task completion
    all_comps = [normalize_completion(r.get("task_completed", "")) for r in valid_rows]
    all_comps_clean = [c for c in all_comps if c is not None]
    g_comp = sum(1 for c in all_comps_clean if c == "completed")
    g_asst = sum(1 for c in all_comps_clean if c == "assisted")
    g_fail = sum(1 for c in all_comps_clean if c == "failed")

    summary = {
        "source_csv": str(csv_path),
        "n_participants": len(participants),
        "participant_ids": participants,
        "n_valid_records": len(valid_rows),
        "cronbach_alpha_5_criteria": cronbach_alpha,
        "task_completion_overall": {
            "completed": g_comp,
            "assisted": g_asst,
            "failed": g_fail,
            "total_answered": len(all_comps_clean),
            "unassisted_rate_pct": round(100.0 * g_comp / len(all_comps_clean), 2) if all_comps_clean else None,
            "overall_success_rate_pct": round(100.0 * (g_comp + g_asst) / len(all_comps_clean), 2) if all_comps_clean else None,
        },
        "criteria_overall": criteria_stats,
        "scenarios": scenario_stats,
    }

    output_dir.mkdir(parents=True, exist_ok=True)
    json_out = output_dir / "human_eval_summary_stats.json"
    json_out.write_text(json.dumps(summary, ensure_ascii=False, indent=2), encoding="utf-8")

    # Render real charts
    chart_out = output_dir / "human_eval_charts.png"
    configure_fonts()
    fig, (ax1, ax2) = plt.subplots(1, 2, figsize=(13.5, 5.5), dpi=160)
    fig.suptitle(
        f"Kết quả Đánh giá Người dùng BookingOne (N = {len(participants)} người tham gia, {len(valid_rows)} lượt kịch bản)",
        fontsize=12.5,
        fontweight="bold",
        y=0.98,
    )

    # Panel A: Per-criterion Mean +/- 95% CI
    c_means = [criteria_stats[c[0]]["mean"] or 0.0 for c in CRITERIA]
    c_err_low = [max(0.0, (criteria_stats[c[0]]["mean"] or 0.0) - (criteria_stats[c[0]]["ci95_low"] or 0.0)) for c in CRITERIA]
    c_err_high = [max(0.0, (criteria_stats[c[0]]["ci95_high"] or 0.0) - (criteria_stats[c[0]]["mean"] or 0.0)) for c in CRITERIA]
    x1 = np.arange(len(CRITERIA))
    bars1 = ax1.bar(x1, c_means, yerr=[c_err_low, c_err_high], capsize=4, color="#0f4c81", alpha=0.88, width=0.55)
    ax1.set_title("Điểm Trung bình & 95% CI theo 5 Tiêu chí", fontsize=10.5, fontweight="bold")
    ax1.set_xticks(x1)
    ax1.set_xticklabels([c[1] for c in CRITERIA], fontsize=9)
    ax1.set_ylim(0, 5.5)
    ax1.set_yticks([1, 2, 3, 4, 5])
    ax1.set_ylabel("Thang đo Likert (1 – 5)")
    ax1.grid(axis="y", linestyle="--", alpha=0.4)
    for b, m in zip(bars1, c_means):
        ax1.text(b.get_x() + b.get_width() / 2, m + 0.15, f"{m:.2f}", ha="center", va="bottom", fontsize=9, fontweight="bold")

    # Panel B: Per-scenario Mean +/- 95% CI
    s_means = [scenario_stats[s[0]]["overall_score"]["mean"] or 0.0 for s in SCENARIOS]
    s_err_low = [max(0.0, (scenario_stats[s[0]]["overall_score"]["mean"] or 0.0) - (scenario_stats[s[0]]["overall_score"]["ci95_low"] or 0.0)) for s in SCENARIOS]
    s_err_high = [max(0.0, (scenario_stats[s[0]]["overall_score"]["ci95_high"] or 0.0) - (scenario_stats[s[0]]["overall_score"]["mean"] or 0.0)) for s in SCENARIOS]
    x2 = np.arange(len(SCENARIOS))
    bars2 = ax2.bar(x2, s_means, yerr=[s_err_low, s_err_high], capsize=4, color="#0d9488", alpha=0.88, width=0.55)
    ax2.set_title("Điểm Trung bình Tổng hợp theo 6 Kịch bản", fontsize=10.5, fontweight="bold")
    ax2.set_xticks(x2)
    ax2.set_xticklabels([s[1] for s in SCENARIOS], fontsize=8.5, rotation=15, ha="right")
    ax2.set_ylim(0, 5.5)
    ax2.set_yticks([1, 2, 3, 4, 5])
    ax2.set_ylabel("Thang đo Likert (1 – 5)")
    ax2.grid(axis="y", linestyle="--", alpha=0.4)
    for b, m in zip(bars2, s_means):
        ax2.text(b.get_x() + b.get_width() / 2, m + 0.15, f"{m:.2f}", ha="center", va="bottom", fontsize=9, fontweight="bold")

    plt.tight_layout(rect=[0.0, 0.02, 1.0, 0.92])
    fig.savefig(chart_out, dpi=160)
    plt.close(fig)

    # Markdown report
    md_lines = [
        "# BÁO CÁO PHÂN TÍCH ĐÁNH GIÁ NGƯỜI DÙNG (HUMAN EVALUATION — BOOKINGONE BC181)",
        "",
        f"- **Số người tham gia hợp lệ:** `{len(participants)}` ({', '.join(participants)})",
        f"- **Tổng số lượt kịch bản hợp lệ:** `{len(valid_rows)}`",
        f"- **Tỷ lệ hoàn thành tự lực:** `{summary['task_completion_overall']['unassisted_rate_pct']}%` "
        f"(tổng hoàn thành gồm có hỗ trợ: `{summary['task_completion_overall']['overall_success_rate_pct']}%`)",
        f"- **Độ tin cậy nội tại (Cronbach's Alpha — 5 tiêu chí):** `{cronbach_alpha}`",
        "",
        "## 1. Thống kê theo 5 Tiêu chí (Thang đo Likert 1–5)",
        "",
        "| Tiêu chí | N | Mean | SD | Median | IQR | 95% CI |",
        "| :--- | :---: | :---: | :---: | :---: | :---: | :---: |",
    ]
    for col, _, full_label in CRITERIA:
        st = criteria_stats[col]
        ci_str = f"[{st['ci95_low']}, {st['ci95_high']}]" if st["ci95_low"] is not None else "N/A"
        md_lines.append(
            f"| {full_label} | {st['n']} | {st['mean']} | {st['sd']} | {st['median']} | {st['iqr']} | {ci_str} |"
        )

    md_lines += [
        "",
        "## 2. Thống kê theo 6 Kịch bản (S1–S6)",
        "",
        "| Kịch bản | Lượt | Hoàn thành (%) | Thời gian TB (s) | Mean tổng | SD | Median | IQR |",
        "| :--- | :---: | :---: | :---: | :---: | :---: | :---: | :---: |",
    ]
    for sid, sname in SCENARIOS:
        sc = scenario_stats[sid]
        ov = sc["overall_score"]
        md_lines.append(
            f"| {sname} | {sc['n_rows']} | {sc['completion']['overall_success_rate_pct']}% | "
            f"{sc['duration_sec']['mean']} | {ov['mean']} | {ov['sd']} | {ov['median']} | {ov['iqr']} |"
        )

    md_out = output_dir / "human_eval_summary_report.md"
    md_out.write_text("\n".join(md_lines) + "\n", encoding="utf-8")

    print(f"[OK] Đã xuất báo cáo thống kê: {md_out}")
    print(f"[OK] Đã xuất JSON thống kê:   {json_out}")
    print(f"[OK] Đã xuất biểu đồ PNG:     {chart_out}")
    return 0


def main() -> int:
    parser = argparse.ArgumentParser(
        description="Phân tích kết quả Human Evaluation (Likert 1-5) cho BookingOne BC181."
    )
    parser.add_argument(
        "--input",
        type=Path,
        default=DEFAULT_CSV,
        help="Đường dẫn tệp CSV dữ liệu khảo sát thật (mặc định: 03_BANG_TONG_HOP_KET_QUA_MAU.csv).",
    )
    parser.add_argument(
        "--output-dir",
        type=Path,
        default=SCRIPT_DIR,
        help="Thư mục xuất kết quả phân tích khi có dữ liệu thật.",
    )
    parser.add_argument(
        "--render-template-preview",
        action="store_true",
        help="Chỉ tạo ảnh mẫu biểu đồ TRỐNG có đóng dấu watermark (0 dữ liệu giả).",
    )
    parser.add_argument(
        "--template-output",
        type=Path,
        default=DEFAULT_TEMPLATE_PNG,
        help="Đường dẫn ảnh PNG đầu ra cho --render-template-preview.",
    )

    args = parser.parse_args()
    if args.render_template_preview:
        render_template_preview(args.template_output)
        return 0

    return analyze_real_data(args.input, args.output_dir)


if __name__ == "__main__":
    sys.exit(main())
