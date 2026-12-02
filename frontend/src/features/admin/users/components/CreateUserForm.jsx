import { useEffect, useState } from 'react'
import { useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { Building2, ChevronDown, Loader2, TriangleAlert } from 'lucide-react'
import { applyFieldErrors } from '@/lib/apiError'
import { cn } from '@/lib/utils'
import { createUser } from '../api'
import { createUserSchema } from '../schemas'
import EmailNameField from '@/components/common/EmailNameField'
import FieldShell, { inputClass } from '@/components/common/FieldShell'
import { generatePassword } from '@/lib/password'
import PasswordGenerator from './PasswordGenerator'
import RoleRadioCards from './RoleRadioCards'

// The company isn't chosen (2026-11-22): every new user joins the Admin's own company and gets access to it
const emptyForm = () => ({
  first_name: '',
  last_name: '',
  email_username: '',
  password: generatePassword(), // a fresh random password every time the form opens
  role: 'accounting_clerk',
  department_id: '',
})

/**
 * The Create user form body + footer (Framer lmhV2DJV1).
 * react-hook-form keeps the values; zod checks them in the browser; the
 * server's 422 errors are put under the matching fields.
 */
export default function CreateUserForm({ company, employeeIdPreview, onCancel, onCreated, onDirtyChange }) {
  const [formError, setFormError] = useState(null)
  const {
    register,
    handleSubmit,
    control,
    setValue,
    setError,
    formState: { errors, isSubmitting, isDirty },
  } = useForm({ resolver: zodResolver(createUserSchema), defaultValues: emptyForm() })

  // Tell the modal whether anything was typed (so a stray click outside doesn't lose it).
  // Curly braces on purpose: an effect may only return nothing or a clean-up function.
  useEffect(() => {
    onDirtyChange?.(isDirty)
  }, [isDirty, onDirtyChange])

  // useWatch = "re-draw when these fields change" (e.g. role -> the email domain shown)
  const [role, password, emailUsername] = useWatch({
    control,
    name: ['role', 'password', 'email_username'],
  })

  const departments = company.departments ?? []

  const onSubmit = async (values) => {
    setFormError(null)
    // only officers are in departments (officer teams, 2026-11-29): other roles never send one
    const payload = { ...values, department_id: values.role === 'accounting_officer' ? values.department_id || null : null }
    try {
      onCreated(await createUser(payload), values)
    } catch (error) {
      if (!applyFieldErrors(error, setError)) setFormError(error)
    }
  }

  const fieldProps = (name) => ({
    id: name,
    'aria-invalid': errors[name] ? true : undefined,
    'aria-describedby': errors[name] ? `${name}-error` : undefined,
    className: inputClass,
    disabled: isSubmitting,
  })

  return (
    <form onSubmit={handleSubmit(onSubmit)} noValidate className="flex min-h-0 flex-1 flex-col">
      <div className="flex min-h-0 flex-1 flex-col gap-5 overflow-y-auto px-6 py-5">
        {/* Personal information */}
        <section className="flex flex-col gap-3">
          <h3 className="text-table-head text-muted-foreground">Personal information</h3>
          <div className="grid grid-cols-1 gap-3.5 sm:grid-cols-2">
            <FieldShell id="first_name" label="First name" required error={errors.first_name?.message}>
              <input {...fieldProps('first_name')} {...register('first_name')} autoComplete="off" autoFocus placeholder="e.g. Maria" />
            </FieldShell>
            <FieldShell id="last_name" label="Last name" required error={errors.last_name?.message}>
              <input {...fieldProps('last_name')} {...register('last_name')} autoComplete="off" placeholder="e.g. Santos" />
            </FieldShell>
            <FieldShell id="employee_id" label="Employee ID" hint="Assigned automatically when you create the user.">
              <input
                id="employee_id"
                readOnly
                tabIndex={-1}
                value={employeeIdPreview.status === 'loading' ? 'Generating…' : (employeeIdPreview.employeeId ?? 'Assigned automatically')}
                className={cn(inputClass, 'cursor-default bg-muted font-mono text-muted-foreground')}
              />
            </FieldShell>
            <EmailNameField
              role={role}
              registration={register('email_username')}
              value={emailUsername}
              error={errors.email_username?.message}
              disabled={isSubmitting}
            />
          </div>
        </section>

        {/* Role */}
        <RoleRadioCards
          value={role}
          onChange={(value) => setValue('role', value, { shouldDirty: true, shouldValidate: true })}
          error={errors.role?.message}
        />

        {/* Assignment: the company is fixed (the Admin's own); an officer may start in one department */}
        <section className="flex flex-col gap-3">
          <h3 className="text-table-head text-muted-foreground">Assignment</h3>
          <div className="grid grid-cols-1 gap-3.5 sm:grid-cols-2">
            <FieldShell id="company_name" label="Company" hint="New users join your company and can use it right away.">
              <div className="relative">
                <Building2
                  className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                  aria-hidden="true"
                />
                <input
                  id="company_name"
                  readOnly
                  tabIndex={-1}
                  value={company.name}
                  className={cn(inputClass, 'cursor-default bg-muted pl-9 text-muted-foreground')}
                />
              </div>
            </FieldShell>

            {role === 'accounting_officer' ? (
              <FieldShell
                id="department_id"
                label="Department"
                error={errors.department_id?.message}
                hint={
                  departments.length === 0
                    ? 'Your company has no departments yet. You can add them to one later.'
                    : 'Optional. They’ll receive this department’s vouchers to review. Add more on the Departments page.'
                }
              >
                <SelectWrap>
                  <select
                    {...fieldProps('department_id')}
                    {...register('department_id')}
                    disabled={isSubmitting || departments.length === 0}
                  >
                    <option value="">{departments.length === 0 ? 'No departments yet' : 'No department (optional)'}</option>
                    {departments.map((d) => (
                      <option key={d.id} value={d.id}>
                        {d.name} ({d.code})
                      </option>
                    ))}
                  </select>
                </SelectWrap>
              </FieldShell>
            ) : (
              <div className="flex min-w-0 flex-col gap-1.5">
                <span className="text-label">Department</span>
                <p className="text-caption rounded-lg bg-muted px-3 py-2.5">
                  Only Accounting Officers are in departments. Clerks choose the department on each voucher; Supervisors work for the whole
                  company.
                </p>
              </div>
            )}
          </div>
        </section>

        <PasswordGenerator
          value={password}
          onGenerate={() => setValue('password', generatePassword(), { shouldValidate: Boolean(errors.password) })}
          error={errors.password?.message}
          disabled={isSubmitting}
        />

        {formError && (
          <div role="alert" className="flex items-start gap-2.5 rounded-[10px] border border-danger/20 bg-danger-soft p-3">
            <TriangleAlert className="mt-0.5 size-4 shrink-0 text-danger" aria-hidden="true" />
            <div>
              <p className="text-body-strong text-danger">{formError.message}</p>
              {formError.requestId && <p className="text-caption mt-0.5">Reference: {formError.requestId}</p>}
            </div>
          </div>
        )}
      </div>

      {/* Footer */}
      <div className="flex flex-wrap items-center justify-between gap-2.5 border-t bg-muted px-6 py-3.5">
        <p className="text-caption">Fields marked * are required</p>
        <div className="flex items-center gap-2.5">
          <button
            type="button"
            onClick={onCancel}
            disabled={isSubmitting}
            className="text-body-strong h-[38px] rounded-lg border bg-card px-4 outline-none hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring/50 disabled:opacity-60"
          >
            Cancel
          </button>
          <button
            type="submit"
            disabled={isSubmitting}
            className="text-auth-button flex h-[38px] items-center gap-2 rounded-lg bg-primary px-[18px] text-primary-foreground outline-none hover:bg-primary/90 focus-visible:ring-3 focus-visible:ring-ring/50 disabled:opacity-70"
          >
            {isSubmitting && <Loader2 className="size-4 animate-spin" aria-hidden="true" />}
            {isSubmitting ? 'Creating…' : 'Create user'}
          </button>
        </div>
      </div>
    </form>
  )
}

/** A native <select> with the design's ▾ arrow. */
function SelectWrap({ children }) {
  return (
    <div className={cn('relative [&>select]:appearance-none [&>select]:pr-9')}>
      {children}
      <ChevronDown
        className="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-muted-foreground"
        aria-hidden="true"
      />
    </div>
  )
}
