"""HTTP checks for the reports API on the isolated November 2026 copy."""
import io
import json
import re
import sys
import zipfile
from decimal import Decimal
from http.cookiejar import CookieJar
from pathlib import Path
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import HTTPCookieProcessor, ProxyHandler, Request, build_opener
from xml.etree import ElementTree

origin, browser_origin, tokens_path, accounts_path = sys.argv[1:]
assert all(urlsplit(url).hostname == "127.0.0.1" for url in (origin, browser_origin)), "Use the isolated local copy"
tokens = json.loads(Path(tokens_path).read_text(encoding="utf-8"))
accounts = json.loads(Path(accounts_path).read_text(encoding="utf-8"))
api_root = origin + "/api/v1/reports"
http = build_opener(ProxyHandler({}))


def api(suffix="", role="accountant", expected=200, method="GET", headers=None):
    request_headers = dict(headers or {})
    if role:
        request_headers["Authorization"] = "Bearer " + tokens[role]
    request = Request(api_root + suffix, headers=request_headers, method=method)
    try:
        response = http.open(request, timeout=30)
    except HTTPError as error:
        response = error
    with response:
        assert response.status == expected, (method, suffix, role, response.status)
        assert response.headers["Content-Type"].startswith("application/json")
        assert response.headers["Cache-Control"] == "no-store"
        assert response.headers.get("Set-Cookie") is None
        payload = json.load(response)
        assert payload["api_version"] == 1
        return response.headers, payload


headers, error = api(role=None, expected=401)
assert headers["WWW-Authenticate"].startswith("Bearer")
assert error["error"]["code"] == "unauthorized"
assert api(role="revoked", expected=401)[1]["error"]["code"] == "unauthorized"
assert api(role=None, headers={"Authorization": "Bearer " + "0" * 64}, expected=401)[1]["error"]["code"] == "unauthorized"
assert api("/not-a-report", expected=404)[1]["error"]["code"] == "report_not_found"
assert api(method="POST", expected=405)[0]["Allow"] == "GET"
assert api("/vacant-areas?unknown=1", expected=422)[1]["error"]["code"] == "invalid_parameters"
assert api("/variable-expenses-part-one?month=2026-10", expected=422)[1]["error"]["code"] == "invalid_parameters"
assert api("/variable-expenses-part-one?month%5B%5D=2026-11", expected=422)[1]["error"]["code"] == "invalid_parameters"
for role in ("manager", "vacancy_only"):
    assert [item["id"] for item in api(role=role)[1]["reports"]] == ["vacant-areas"]
    assert api("/variable-expenses-part-one", role=role, expected=403)[1]["error"]["code"] == "forbidden"

catalog = api()[1]["reports"]
assert [item["id"] for item in catalog] == ["vacant-areas","variable-expenses-part-one"]
assert catalog[1]["parameters"]["month"] == {"default":"2026-11","values":["2026-11"]}

response = api("/variable-expenses-part-one?month=2026-11")[1]
assert response["schema_version"] == 1 and response["parameters"] == {"month":"2026-11"}
expenses = response["data"]
assert expenses["payment_as_of"] == "2026-12-10"
assert expenses["supplier_totals"] == {
    "received":46,"expected":46,"missing":0,"payable_missing":0,"charged":"355469.43",
    "adjustment":"-4342.70","net":"351126.73","payable":"350530.37",
    "positive_adjustments":"3214.79","negative_adjustments":"-7557.49",
}
totals = expenses["totals"]
assert totals == {
    "reimbursable":"207828.41","to_bill":"0.00","posted":"218219.42","paid":"40696.20",
    "balance":"177523.22","noncompensated":"150855.81","allocated_charges":"358684.22",
    "posted_before_vat":"207827.97","posted_vat":"10391.45","without_compensation":"150856.25",
    "current_charges":"355469.43","positive_adjustments":"3214.79","negative_adjustments":"-7557.49",
}
collections = expenses["collections"]
assert collections["paid"] == {"invoice_count":2,"amount":"40696.20"}
assert collections["waiting"] == {"invoice_count":10,"amount":"177523.22"}
assert collections["overdue"] == {"invoice_count":0,"amount":"0.00"}
assert Decimal(totals["paid"]) + Decimal(totals["balance"]) == Decimal(totals["posted"])
assert len(expenses["rows"]) == 12 and {row["overdue_from"] for row in expenses["rows"]} == {"2026-12-14"}
assert expenses["overdue_business_days"] == 3
supplier = expenses["supplier_totals"]
assert Decimal(supplier["positive_adjustments"]) + Decimal(supplier["negative_adjustments"]) == Decimal(supplier["adjustment"])
assert Decimal(supplier["charged"]) + Decimal(supplier["positive_adjustments"]) == Decimal(totals["allocated_charges"])
for row in expenses["rows"]:
    invoice = row["invoice"]
    assert invoice["state"] == "posted" and invoice["number"] and invoice["date"]
    assert Decimal(invoice["amount_before_vat"]) + Decimal(invoice["vat"]) == Decimal(invoice["amount"])
    assert Decimal(row["paid"]) + Decimal(row["balance"]) == Decimal(invoice["amount"])
    assert row["collection_status"] in {"paid","waiting","overdue"}
assert not any("reference" in row["invoice"] for row in expenses["rows"])
assert api("/variable-expenses-part-one")[1]["data"] == expenses

vacancy = api("/vacant-areas")[1]["data"]
assert vacancy["rows"] and vacancy["totals"]["count"] == len(vacancy["rows"])
assert not any("tenant" in row for row in vacancy["rows"])
assert all({"previous_tenant","previous_start","previous_end"} <= row.keys() for row in vacancy["rows"])
assert any(row["previous_tenant"] is None for row in vacancy["rows"])


cookies = CookieJar()
browser_http = build_opener(ProxyHandler({}), HTTPCookieProcessor(cookies))
login_url = browser_origin + "/login"
with browser_http.open(login_url, timeout=10) as response:
    login_html = response.read().decode()
csrf = re.search(r'name="_csrf"\s+value="([^"]+)"', login_html).group(1)
credential = accounts["accountant"]
with browser_http.open(Request(login_url, urlencode({"_csrf":csrf, **credential}).encode()), timeout=20) as response:
    assert not response.url.endswith("/login")
cookie = "; ".join(f"{item.name}={item.value}" for item in cookies)
assert cookie
assert api(role=None, headers={"Cookie":cookie}, expected=401)[1]["error"]["code"] == "unauthorized"
with browser_http.open(browser_origin + "/rental/document-schedule?month=2026-11&type=variable-1&report=1",timeout=20) as response:
    html = " ".join(response.read().decode().replace("&nbsp;", " ").split())
    assert "Переменные расходы · часть 1" in html
    assert all(value in html for value in ("350 530,37 ₽","40 696,20 ₽","177 523,22 ₽"))
with browser_http.open(browser_origin + "/rental/objects?flag=free&export=xlsx", timeout=20) as response:
    assert "spreadsheetml" in response.headers["Content-Type"]
    workbook = response.read()
with zipfile.ZipFile(io.BytesIO(workbook)) as archive:
    sheet = ElementTree.fromstring(archive.read("xl/worksheets/sheet1.xml"))
ns = {"s":"http://schemas.openxmlformats.org/spreadsheetml/2006/main"}
xlsx_rows = sheet.findall("s:sheetData/s:row", ns)


def cell(row, column):
    element = row.find(f"s:c[@r='{column}{row.get('r')}']",ns)
    return element.findtext("s:is/s:t", namespaces=ns) if element.get("t") == "inlineStr" else element.findtext("s:v", namespaces=ns)


def amount(number):
    return None if number in (None,"—") else Decimal(number)


objects = [(cell(row,"A"),amount(cell(row,"D")),amount(cell(row,"G")))
           for row in xlsx_rows if int(row.get("r")) >= 6 and cell(row,"B")]
assert objects == [(row["object"], amount(row["area_m2"]), amount(row["previous_monthly_rent"]))
                   for row in vacancy["rows"]]

def period(row):
    end = row["previous_end"]
    start = row["previous_start"]
    if end is None:
        return "—"
    end_text = ".".join(reversed(end.split("-")))
    return ".".join(reversed(start.split("-"))) + "–" + end_text if start else "до " + end_text


history = [(cell(row,"E"),cell(row,"F")) for row in xlsx_rows if int(row.get("r")) >= 6 and cell(row,"B")]
assert history == [(row["previous_tenant"] or "—", period(row)) for row in vacancy["rows"]]
overall = xlsx_rows[-1]
assert amount(cell(overall,"D")) == amount(vacancy["totals"]["area_m2"])
assert amount(cell(overall,"G")) == amount(vacancy["totals"]["previous_monthly_rent"])

print("Reports API auth, scope, errors, November reconciliation and vacancy XLSX parity passed.")
