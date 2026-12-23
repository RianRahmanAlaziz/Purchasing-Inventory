import test from "node:test";
import assert from "node:assert/strict";
import {readFileSync} from "node:fs";
import vm from "node:vm";
import ts from "typescript";
import * as helpers from "../dashboard-data.ts";
import {canAccessModule} from "../../dashboard/constants/navigation.ts";
const user={id:1,name:"GA",roles:["staff_hr_ga"],permissions:["maintenance.ga-dashboard.view"],employee_id:null};
const report={company_id:null,company_ids:[1,2],timezone:"Asia/Jakarta",as_of_utc:"2026-12-20T08:00:00Z",period:{from:"2026-12-01",to:"2026-12-31"},km_compliance:{date:"2026-12-20",statuses:{on_time:8,late:2},evaluated_obligations:10,on_time_percent:80},service:{plan_statuses:{due:1,overdue:2},assets_due_or_overdue:2},documents:{validity_statuses:[],check_statuses:[]},requests:{statuses:{requested:3}},work_orders:{statuses:{completed:1},open:1},assets:{total:17,active:12,active_by_type:{vehicle:2}},vehicle_loans:{statuses:[]},disposals:{statuses:[]},atk:{total_skus:8,low_stock_skus:2},facility:{scheduled:4,completed:2,cancelled:0,overdue:1},leases:{terms_in_period:5,due_today:1,date_passed:2,checked_in_period:3},basis:{}};
const ready=data=>({data,loading:false,error:""});
function view({account=user,lookup=ready([{id:1,name:"PT A"},{id:2,name:"PT B"}]),summary=ready(report),selection=null,guard=false,downloadFetch=async()=>Response.json({message:"Forbidden"},{status:403})}={}){
 let state=0;const calls=[];const updates=[];const exports={};const jsx=(type,props)=>({type,props});
 const code=ts.transpileModule(readFileSync(new URL("../GaDashboard.tsx",import.meta.url),"utf8"),{compilerOptions:{module:ts.ModuleKind.CommonJS,target:ts.ScriptTarget.ES2022,jsx:ts.JsxEmit.ReactJSX}}).outputText;
 vm.runInNewContext(code,{exports,Number,Date,URLSearchParams,AbortController,require(name){
  if(name==="react/jsx-runtime")return {jsx,jsxs:jsx};
  if(name==="react")return {useState(initial){const index=state++;return [index===1?selection:index===2?helpers.initialFilters("2026-12-20"):typeof initial==="function"?initial():initial,value=>updates.push({index,value})];},useEffect(){},useRef:()=>({current:null})};
  if(name==="@/features/auth/Session")return {useSession:()=>account};
  if(name==="@/features/dashboard/constants/navigation")return {canAccessModule};
  if(name==="@/features/modules/hooks/useApiData")return {useApiData(path){calls.push(path);return path==="maintenance/ga-dashboard/companies"?lookup:path?summary:ready(null);}};
  if(name==="./dashboard-data")return helpers;
  if(name==="./maintenance.css")return {};
  if(name==="@/lib/availability")return {operationalFetch:downloadFetch};
  for(const component of ["Button","Icon"])if(name.endsWith("/"+component))return {[component]:component};
  throw Error(name);
 }});
 function expand(node){if(Array.isArray(node))return node.map(expand);if(!node||typeof node!=="object")return node;if(typeof node.type==="function")return expand(node.type(node.props));return {...node,props:{...node.props,children:expand(node.props?.children)}};}
 const tree=expand(guard?exports.GaDashboard({today:"2026-12-20"}):exports.ScopedDashboard({today:"2026-12-20",user:account}));
 const nodes=node=>Array.isArray(node)?node.flatMap(nodes):node&&typeof node==="object"?[node,...nodes(node.props?.children)]:[];
 const text=node=>Array.isArray(node)?node.map(text).join(" "):node&&typeof node==="object"?text(node.props?.children):typeof node==="string"||typeof node==="number"?String(node):"";
 return {calls,updates,nodes:nodes(tree),text:text(tree)};
}
test("GA filters respect API period and KM rules including leap dates",()=>{
 assert.equal(helpers.initialFilters("2024-02-20").to,"2024-02-29");
 const filters={from:"2024-01-01",to:"2024-12-31",kmDate:"2024-12-01"};assert.equal(helpers.dashboardQuery("2",filters,"2024-12-31").error,"");
 for(const invalid of [{...filters,to:"2025-01-01"},{...filters,from:"2024-02-30"},{...filters,kmDate:"2025-01-01"},{...filters,to:"2023-12-31"}])assert.equal(helpers.dashboardQuery("2",invalid,"2024-12-31").path,null);
 const path=helpers.dashboardQuery("2",filters,"2024-12-31").path;assert.match(path,/company_id=2/);assert.match(path,/date_from=2024-01-01/);assert.equal(helpers.dashboardQuery("",filters,"2024-12-31").path,null);
});
test("status arrays from PHP and zero remain distinct from invalid counts",()=>{
 assert.deepEqual(helpers.countEntries([]),[]);assert.deepEqual(helpers.countEntries({due:0,bad:-1,str:"2",float:1.5}),[["due",0]]);assert.equal(helpers.countLabel(0),"0");assert.equal(helpers.countLabel(undefined),"—");
});
test("direct URL guard rejects unrelated and export-only permission before any API request",()=>{
 for(const permissions of [[],["maintenance.ga-reports.export"],["items.view","inventory.view"]]){const result=view({account:{...user,roles:["super_admin"],permissions},guard:true});assert.deepEqual(result.calls,[]);assert.match(result.text,/tidak memiliki izin/);}
});
test("dashboard maps backend metrics and explains snapshot, KM and lease bases",()=>{
 const result=view();assert.match(result.text,/17/);assert.match(result.text,/80%/);assert.match(result.text,/10 kewajiban/);assert.match(result.text,/Snapshot saat ini/);assert.match(result.text,/bukan transaksi dalam periode/);assert.match(result.text,/tidak menunjukkan status pembayaran/);
 for(const heading of ["Masa berlaku dokumen","Pemeriksaan dokumen","Maintenance Request","Work Order","Peminjaman kendaraan","Asset Disposal","Jenis aset aktif","Persediaan ATK","Inspeksi fasilitas","Monitoring termin sewa gedung"])assert.ok(result.text.includes(heading),heading);
 assert.equal(result.calls.length,2);assert.ok(result.calls.every(path=>!path||path.startsWith("maintenance/")));assert.ok(!result.nodes.some(node=>node.type==="Button"&&String(node.props.children).includes("Ekspor")));
});
test("PT switch cannot render another company's response and sends exact filters",()=>{
 const result=view({selection:"2"});assert.match(result.calls[1],/company_id=2/);assert.match(result.text,/tidak sesuai PT/);assert.ok(!result.text.includes("Snapshot saat ini"));
});
test("loading, refresh, forbidden, network and absent scope never show stale report",()=>{
 for(const [options,expected] of [
  [{summary:{...ready(report),loading:true}},/Memuat ringkasan PT/],
  [{summary:{...ready(report),error:"forbidden",status:403}},/Akses PT atau izin/],
  [{lookup:{...ready([{id:1,name:"Old"}]),loading:true}},/Memuat PT sesuai akses/],
  [{lookup:{data:null,loading:false,error:"Koneksi gagal"}},/Koneksi gagal/],
  [{lookup:ready([])},/Belum ada akses PT Maintenance/],
  [{lookup:ready([{id:2,name:"PT B"}]),selection:"1"},/PT yang dipilih tidak lagi tersedia/]
 ]){const result=view(options);assert.match(result.text,expected);assert.ok(!result.text.includes("Snapshot saat ini"));}
});
test("empty backend summaries display zero and no evaluated obligations without fake percentages",()=>{
 const result=view({summary:ready({...report,assets:{total:0,active:0,active_by_type:[]},km_compliance:{date:"2026-12-20",statuses:[],evaluated_obligations:0,on_time_percent:null}})});
 assert.match(result.text,/Belum ada kewajiban yang terevaluasi/);assert.ok(!result.text.includes("0%"));assert.match(result.text,/Belum ada data status/);
});
test("CSV button requires export permission in addition to guarded dashboard access",()=>{
 const result=view({account:{...user,permissions:[...user.permissions,"maintenance.ga-reports.export"]}});
 const button=result.nodes.find(node=>node.type==="Button"&&Array.isArray(node.props.children)&&node.props.children.includes("Ekspor CSV"));assert.ok(button);assert.ok(!button.props.disabled);
});

test("export403 revalidates company scope before keeping dashboard metrics",async()=>{
 const result=view({account:{...user,permissions:[...user.permissions,"maintenance.ga-reports.export"]}});
 const button=result.nodes.find(node=>node.type==="Button"&&Array.isArray(node.props.children)&&node.props.children.includes("Ekspor CSV"));
 button.props.onClick();await new Promise(resolve=>setImmediate(resolve));
 assert.ok(result.updates.some(update=>update.index===0&&typeof update.value==="function"&&update.value(0)===1));
});

test("all scope omits company_id and defaults to only PT for a single grant",()=>{
 const filters=helpers.initialFilters("2026-12-20");
 assert.ok(!helpers.dashboardQuery("all",filters,"2026-12-20").path.includes("company_id"));
 assert.equal(helpers.defaultCompany([{id:9,name:"One"}]),"9");
 assert.equal(helpers.defaultCompany([{id:9},{id:10}]),"all");
 assert.equal(helpers.defaultCompany([]),"");
});
test("Jakarta defaults cross midnight, month, leap year and year boundary",()=>{
 for(const [utc,day,last] of [["2026-12-31T16:59:59Z","2026-12-31","2026-12-31"],["2026-12-31T17:00:00Z","2027-01-01","2027-01-31"],["2024-02-28T17:00:00Z","2024-02-29","2024-02-29"],["2024-02-29T17:00:00Z","2024-03-01","2024-03-31"]]){
  assert.equal(helpers.jakartaToday(new Date(utc)),day);assert.equal(helpers.initialFilters(day).to,last);
 }
});

test("prerender paints the static heading without reading a clock or requesting data",()=>{
 const source=readFileSync(new URL("../GaDashboard.tsx",import.meta.url),"utf8");
 const page=readFileSync(new URL("../../../app/(cms)/maintenance-dashboard/page.tsx",import.meta.url),"utf8");
 assert.ok(!page.includes("new Date")&&!page.includes("connection"));
 const result=view({guard:true});
 assert.deepEqual(result.calls,[]);assert.match(result.text,/Menyiapkan filter tanggal WIB/);
 assert.ok(source.includes('jakartaToday(new Date())'));assert.ok(source.includes('document.removeEventListener("visibilitychange",tick)'));
});
test("all response is rejected when the selected filter is a single company",()=>{
 const result=view({selection:"1",summary:ready(report)});
 assert.match(result.text,/Respons ringkasan tidak sesuai PT/);assert.ok(!result.text.includes("Snapshot saat ini"));
});
