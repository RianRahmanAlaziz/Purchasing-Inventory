import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";
import { activeApp } from "../catalog.ts";
import { visibleNavigation } from "../../dashboard/constants/navigation.ts";

const apps = [
  {key:"inventory",name:"Inventory",description:"Kelola persediaan kantor",icon:"box",color:"#0D9488",href:"/apps/inventory",links:[]},
  {key:"purchasing",name:"Purchasing",description:"Pesanan supplier",icon:"cart",color:"#2563EB",href:"/apps/purchasing",links:[]},
];
const nodes = node => Array.isArray(node) ? node.flatMap(nodes) : node && typeof node === "object" ? [node,...nodes(node.props?.children)] : [];
function launcher(user = {name:"Budi",roles:[],permissions:[],employee_id:null}) {
  let query = "";
  const exports = {};
  const jsx = (type,props) => ({type,props});
  const code = ts.transpileModule(readFileSync(new URL("../Launcher.tsx",import.meta.url),"utf8"), {
    compilerOptions:{module:ts.ModuleKind.CommonJS,target:ts.ScriptTarget.ES2022,jsx:ts.JsxEmit.ReactJSX},
  }).outputText;
  vm.runInNewContext(code + "\nexports.Apps = Apps;", {exports,require(name) {
    if(name === "react/jsx-runtime") return {jsx,jsxs:jsx};
    if(name === "react") return {createContext:()=>({}),useContext:()=>apps,useState:()=>[query,value=>{query=value;} ]};
    if(name === "next/link") return {default:"Link",__esModule:true};
    if(name === "next/navigation") return {usePathname:()=>"/apps/inventory"};
    if(name === "@/components/ui/Icon") return {Icon:"Icon"};
    if(name === "@/features/auth/Session") return {useSession:()=>user};
    if(name === "@/features/dashboard/constants/navigation") return {visibleNavigation};
    if(name === "./ModuleOverview") return {ModuleOverview:"ModuleOverview"};
    if(name === "./overview-data") return {supportsOverview:()=>true};
    if(name === "./catalog") return {activeApp};
    throw new Error(name);
  }});
  return exports;
}

test("launcher menggunakan ikon existing40px, tooltip deskripsi, dan tujuan aplikasi aktif",()=>{
  const all = nodes(launcher().Apps({}));
  const links = all.filter(node=>node.type === "Link");
  assert.equal(links.length,2);
  assert.equal(links[0].props.href,"/apps/inventory");
  assert.equal(links[0].props["aria-current"],"true");
  assert.equal(links[0].props.title,apps[0].description);
  assert.deepEqual(all.filter(node=>node.type === "Icon").map(node=>node.props.size),[18,40,40]);
  assert.ok(!all.some(node=>node.type === "small"));
});

test("pencarian tetap menerima deskripsi dan menampilkan kondisi kosong",()=>{
  const view = launcher();
  nodes(view.Apps({})).find(node=>node.type === "input").props.onChange({target:{value:"  PERSEDIAAN  "}});
  let all = nodes(view.Apps({}));
  assert.equal(all.filter(node=>node.type === "Link").length,1);
  all.find(node=>node.type === "input").props.onChange({target:{value:"tidak ditemukan"}});
  all = nodes(view.Apps({}));
  assert.equal(all.filter(node=>node.type === "Link").length,0);
  assert.ok(all.some(node=>node.props?.role === "status"));
});

test("shortcut master mengikuti izin dan mapping ikon navigasi",()=>{
  assert.ok(!nodes(launcher().Launcher({date:"Tanggal pengujian"})).some(node=>node.type === "nav"));
  const view = launcher({name:"Admin",roles:["super_admin"],permissions:["companies.view"],employee_id:null});
  const all = nodes(view.Launcher({date:"Tanggal pengujian"}));
  const links = all.filter(node=>node.type === "Link");
  assert.equal(links.length,1);
  assert.equal(links[0].props.href,"/companies");
  assert.ok(nodes(links[0]).some(node=>node.type === "Icon" && node.props.name === "company"));
  assert.ok(!nodes(view.AppHome()).some(node=>node.props?.className === "erp-app-tile"));
});
