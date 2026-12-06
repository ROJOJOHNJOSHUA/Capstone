import { Pencil } from 'lucide-react';
import { getOrganizationalMemberAvatarUrl } from '../services/api';

function OrganizationProfile({ member, position, emphasis = false, onEdit }) {
  return (
    <div className="flex flex-col items-center">
      <article className={`relative z-10 flex h-[104px] w-[88px] shrink-0 flex-col items-center overflow-hidden rounded-lg border bg-white p-1.5 text-center shadow-[0_4px_12px_rgba(83,65,34,0.07)] ${emphasis ? 'border-[#d7b57a]' : 'border-[#e6ddcf]'}`}>
        <img src={member.image || '/diocese.png'} alt={member.name} className="h-12 w-12 shrink-0 rounded-md object-contain" />
        <p className="mt-1 h-8 line-clamp-4 text-[7px] font-bold uppercase leading-tight tracking-[0.03em] text-[#273746]">{member.name}</p>
        <p className="mt-auto pt-1.5 text-[7px] font-semibold uppercase leading-tight tracking-[0.06em] text-[#b18a45]">{position}</p>
      </article>
      {onEdit && (
        <button
          type="button"
          onClick={onEdit}
          aria-label={`Edit ${member.name}`}
          className="mt-1 inline-flex items-center gap-1 rounded-md border border-slate-200 bg-white px-2 py-1 text-[10px] font-medium text-slate-600 hover:bg-slate-50"
        >
          <Pencil className="h-3 w-3" /> Edit
        </button>
      )}
    </div>
  );
}

export default function OrganizationTree({ members = [], loading = false, onEdit }) {
  if (loading) return <p className="py-10 text-sm text-slate-500">Loading parish organization…</p>;
  if (!members.length) return <p className="py-10 text-sm text-slate-500">Parish organization information is not available.</p>;

  const childrenByParent = new Map();
  members.forEach((member) => {
    if (member.parent_id == null) return;
    const key = String(member.parent_id);
    childrenByParent.set(key, [...(childrenByParent.get(key) || []), member]);
  });
  const toProfile = (member) => ({
    name: member.full_name,
    image: getOrganizationalMemberAvatarUrl(member),
    position: member.position,
  });
  const editHandler = (member) => (onEdit ? () => onEdit(member) : undefined);
  const priest = members.find((member) => member.department === 'Parish Priest');
  const roots = members.filter((member) => {
    if (member.id === priest?.id || !member.parent_id) return member.id !== priest?.id;
    const parent = members.find((candidate) => String(candidate.id) === String(member.parent_id));
    return !parent || parent.department !== member.department;
  });
  const departmentOrder = ['Parish Finance Council', 'Parish Office', 'Parish Pastoral Council', 'Parish Members'];
  const departments = [...new Set(roots.map((member) => member.department))].sort((a, b) => {
    const aIndex = departmentOrder.indexOf(a);
    const bIndex = departmentOrder.indexOf(b);
    return (aIndex < 0 ? departmentOrder.length : aIndex) - (bIndex < 0 ? departmentOrder.length : bIndex);
  });
  const departmentPlacement = {
    'Parish Finance Council': 'xl:col-start-1 xl:row-start-1',
    'Parish Members': 'xl:col-start-3 xl:row-start-1',
  };
  const centerDepartments = ['Parish Office', 'Parish Pastoral Council'];
  const firstCenterDepartment = departments.find((department) => centerDepartments.includes(department));
  const renderDepartment = (department) => {
    const departmentMembers = roots.filter((member) => member.department === department);
    return (
      <section key={department} className={`min-w-[188px] rounded-xl border border-[#e6ddcf] bg-[#fffdf9] p-3 ${departmentPlacement[department] || ''}`}>
        <h3 className="mb-3 text-center text-[9px] font-bold uppercase tracking-[0.14em] text-[#b18a45]">{department}</h3>
        <div className="flex flex-wrap justify-center gap-2">{departmentMembers.map((member) => renderNode(member, department))}</div>
      </section>
    );
  };
  const renderNode = (member, department) => (
    <div key={member.id} className="flex flex-col items-center">
      <OrganizationProfile
        member={toProfile(member)}
        position={member.position}
        onEdit={editHandler(member)}
      />
      {(childrenByParent.get(String(member.id)) || []).filter((child) => child.department === department).length > 0 && (
        <div className="mt-2 flex w-full flex-col items-center border-l border-[#d7b57a] pl-2 sm:pl-3">
          {(childrenByParent.get(String(member.id)) || []).filter((child) => child.department === department).map((child) => renderNode(child, department))}
        </div>
      )}
    </div>
  );

  return (
    <div className="organization-tree-viewport overflow-x-auto pb-3">
      <div className="mx-auto flex min-w-fit flex-col items-center px-2 sm:px-4">
        {priest && <>
          <OrganizationProfile
            member={toProfile(priest)}
            position={priest.position}
            emphasis
            onEdit={editHandler(priest)}
          />
          {roots.length > 0 && <span className="h-5 w-px bg-[#d7b57a]" aria-hidden="true" />}
        </>}
        {!priest && roots.map((member) => (
          <OrganizationProfile
            key={member.id}
            member={toProfile(member)}
            position={member.position}
            emphasis
            onEdit={editHandler(member)}
          />
        ))}
        <div className="grid w-full grid-cols-1 items-start gap-4 sm:grid-cols-2 xl:grid-cols-3">
          {departments.map((department) => {
            if (centerDepartments.includes(department)) {
              if (department !== firstCenterDepartment) return null;
              return (
                <div key="center-departments" className="flex flex-col gap-4 xl:col-start-2 xl:row-start-1">
                  {centerDepartments.filter((item) => departments.includes(item)).map(renderDepartment)}
                </div>
              );
            }
            return renderDepartment(department);
          })}
          {!priest && members.filter((member) => !roots.includes(member)).map((member) => (
            <section key={member.id} className="rounded-xl border border-[#e6ddcf] bg-[#fffdf9] p-3">
              <p className="mb-2 text-xs text-slate-500">Reports to {member.parent_name || 'parish leadership'}</p>
              <OrganizationProfile
                member={toProfile(member)}
                position={member.position}
                onEdit={editHandler(member)}
              />
            </section>
          ))}
        </div>
      </div>
    </div>
  );
}
